#include "rabbitmq_worker.hpp"
#include "postgres_promotion.hpp"
#include "cours_annule_handler.hpp"
#include "promotion_avec_pannes.hpp"

#include <cstdlib>
#include <exception>
#include <cmath>
#include <iostream>
#include <stdexcept>
#include <string>

namespace {

std::string environment_or(const char* name, const char* fallback) {
    const char* value = std::getenv(name);
    return value == nullptr || *value == '\0' ? fallback : value;
}

int port_or_default() {
    const std::string value = environment_or("AMQP_PORT", "5672");
    try {
        const int port = std::stoi(value);
        if (port < 1 || port > 65535) {
            throw std::out_of_range("port");
        }
        return port;
    } catch (const std::exception&) {
        throw std::runtime_error("AMQP_PORT doit être un port compris entre 1 et 65535");
    }
}

double failure_rate_or_default() {
    const char* configured = std::getenv("WORKER_FAILURE_RATE");
    if (configured == nullptr || *configured == '\0') {
        return 0.0;
    }
    try {
        const std::string text(configured);
        std::size_t parsed_characters = 0;
        const double rate = std::stod(text, &parsed_characters);
        if (parsed_characters != text.size() || !std::isfinite(rate) || rate < 0.0 || rate > 1.0) {
            throw std::invalid_argument("out of range");
        }
        return rate;
    } catch (const std::exception&) {
        throw std::runtime_error("WORKER_FAILURE_RATE doit être un nombre compris entre 0 et 1");
    }
}

}

int main() {
    try {
        cleancodesport::PromotionListeAttentePostgres promotion(
            environment_or("DATABASE_URL", "postgres://app:app@postgres:5432/sport"));
        cleancodesport::PromotionAvecPannesAleatoires promotion_avec_pannes(
            promotion,
            failure_rate_or_default());
        cleancodesport::TraiterPlaceLiberee traitement_place_liberee(promotion_avec_pannes);
        cleancodesport::NotificationCoursAnnuleJournal journal_notifications_cours_annule;
        cleancodesport::NotificationCoursAnnuleAvecPannes notifications_cours_annule(
            journal_notifications_cours_annule,
            failure_rate_or_default());
        cleancodesport::TraiterCoursAnnule traitement_cours_annule(promotion, notifications_cours_annule);
        cleancodesport::RabbitMqWorker worker(
            environment_or("AMQP_HOST", "rabbitmq"),
            port_or_default(),
            environment_or("AMQP_USER", "guest"),
            environment_or("AMQP_PASSWORD", "guest"),
            environment_or("AMQP_VHOST", "/"),
            traitement_place_liberee,
            traitement_cours_annule);
        worker.run();
    } catch (const std::exception& exception) {
        std::cerr << "Erreur worker : " << exception.what() << std::endl;
        return 1;
    }
    return 0;
}
