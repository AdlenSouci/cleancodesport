#include "postgres_promotion.hpp"

#include <memory>
#include <iostream>
#include <stdexcept>
#include <string>
#include <vector>

namespace cleancodesport {
namespace {

using Result = std::unique_ptr<PGresult, decltype(&PQclear)>;

Result execute(PGconn* connection, const std::string& sql) {
    Result result(PQexec(connection, sql.c_str()), PQclear);
    if (!result || PQresultStatus(result.get()) != PGRES_COMMAND_OK) {
        throw std::runtime_error("Requête PostgreSQL échouée : " + std::string(PQerrorMessage(connection)));
    }
    return result;
}

Result query(PGconn* connection, const std::string& sql, const std::vector<const char*>& parameters) {
    Result result(
        PQexecParams(
            connection,
            sql.c_str(),
            static_cast<int>(parameters.size()),
            nullptr,
            parameters.data(),
            nullptr,
            nullptr,
            0),
        PQclear);
    if (!result || PQresultStatus(result.get()) != PGRES_TUPLES_OK) {
        throw std::runtime_error("Lecture PostgreSQL échouée : " + std::string(PQerrorMessage(connection)));
    }
    return result;
}

std::string value(PGresult* result, int row, int column) {
    return PQgetvalue(result, row, column);
}

}

PromotionListeAttentePostgres::PromotionListeAttentePostgres(const std::string& connection_string)
    : connection_(PQconnectdb(connection_string.c_str())) {
    if (connection_ == nullptr || PQstatus(connection_) != CONNECTION_OK) {
        const std::string reason = connection_ == nullptr
            ? "impossible d'allouer la connexion PostgreSQL"
            : PQerrorMessage(connection_);
        if (connection_ != nullptr) {
            PQfinish(connection_);
            connection_ = nullptr;
        }
        throw std::runtime_error("Connexion PostgreSQL impossible : " + reason);
    }
}

PromotionListeAttentePostgres::~PromotionListeAttentePostgres() {
    if (connection_ != nullptr) {
        PQfinish(connection_);
    }
}

PromotionListeAttente::Resultat PromotionListeAttentePostgres::promouvoirPremier(
    const std::string& event_id,
    const std::string& cours_id) {
    bool transaction_ouverte = false;
    try {
        execute(connection_, "BEGIN");
        transaction_ouverte = true;

        const auto evenement = query(
            connection_,
            "INSERT INTO evenements_traites (event_id) VALUES ($1::uuid) "
            "ON CONFLICT (event_id) DO NOTHING RETURNING event_id",
            {event_id.c_str()});
        if (PQntuples(evenement.get()) == 0) {
            execute(connection_, "COMMIT");
            transaction_ouverte = false;
            return {true, std::nullopt};
        }

        const auto cours = query(
            connection_,
            "SELECT places, statut FROM cours WHERE id = $1::uuid FOR UPDATE",
            {cours_id.c_str()});
        if (PQntuples(cours.get()) != 1) {
            throw std::runtime_error("Cours absent lors de la promotion : " + cours_id);
        }
        const int capacite = std::stoi(value(cours.get(), 0, 0));
        if (value(cours.get(), 0, 1) == "annule") {
            execute(connection_, "COMMIT");
            transaction_ouverte = false;
            return {false, std::nullopt};
        }

        const auto inscrits = query(
            connection_,
            "SELECT COUNT(*) FROM inscriptions WHERE cours_id = $1::uuid AND statut = 'inscrit'",
            {cours_id.c_str()});
        const int nombre_inscrits = std::stoi(value(inscrits.get(), 0, 0));
        if (nombre_inscrits >= capacite) {
            execute(connection_, "COMMIT");
            transaction_ouverte = false;
            return {false, std::nullopt};
        }

        const auto attente = query(
            connection_,
            "SELECT participant_id::text, position FROM inscriptions "
            "WHERE cours_id = $1::uuid AND statut = 'en_liste_attente' "
            "ORDER BY position ASC LIMIT 1 FOR UPDATE",
            {cours_id.c_str()});
        if (PQntuples(attente.get()) == 0) {
            execute(connection_, "COMMIT");
            transaction_ouverte = false;
            return {false, std::nullopt};
        }
        const std::string participant_id = value(attente.get(), 0, 0);
        const std::string ancienne_position = value(attente.get(), 0, 1);
        const std::string nouvelle_position = std::to_string(nombre_inscrits + 1);

        const auto version = query(
            connection_,
            "UPDATE cours SET version = version + 1 WHERE id = $1::uuid RETURNING id",
            {cours_id.c_str()});
        if (PQntuples(version.get()) != 1) {
            throw std::runtime_error("Impossible d'incrémenter la version du cours " + cours_id);
        }

        const auto promotion = query(
            connection_,
            "UPDATE inscriptions SET statut = 'inscrit', position = $3::integer "
            "WHERE cours_id = $1::uuid AND participant_id = $2::uuid "
            "AND statut = 'en_liste_attente' RETURNING participant_id",
            {cours_id.c_str(), participant_id.c_str(), nouvelle_position.c_str()});
        if (PQntuples(promotion.get()) != 1) {
            throw std::runtime_error("La promotion du participant a échoué : " + participant_id);
        }

        query(
            connection_,
            "UPDATE inscriptions SET position = position - 1 "
            "WHERE cours_id = $1::uuid "
            "AND statut = 'en_liste_attente' AND position > $2::integer "
            "RETURNING participant_id",
            {cours_id.c_str(), ancienne_position.c_str()});
        execute(connection_, "COMMIT");
        transaction_ouverte = false;
        return {false, participant_id};
    } catch (...) {
        if (transaction_ouverte) {
            try {
                execute(connection_, "ROLLBACK");
            } catch (const std::exception& rollback_error) {
                std::cerr << "Échec du rollback PostgreSQL : " << rollback_error.what() << std::endl;
            } catch (...) {
                std::cerr << "Échec inattendu du rollback PostgreSQL" << std::endl;
            }
        }
        throw;
    }
}

bool PromotionListeAttentePostgres::dejaTraite(const std::string& event_id) {
    const auto result = query(
        connection_,
        "SELECT 1 FROM evenements_traites WHERE event_id = $1::uuid",
        {event_id.c_str()});
    return PQntuples(result.get()) != 0;
}

void PromotionListeAttentePostgres::marquerTraite(const std::string& event_id) {
    query(
        connection_,
        "INSERT INTO evenements_traites (event_id) VALUES ($1::uuid) "
        "ON CONFLICT (event_id) DO NOTHING RETURNING event_id",
        {event_id.c_str()});
}

}
