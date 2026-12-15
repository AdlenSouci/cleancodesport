#include "cours_annule_handler.hpp"

#include <cstdlib>
#include <iostream>
#include <set>
#include <stdexcept>
#include <string>

namespace {

class RegistreMemoire final : public cleancodesport::RegistreEvenementsTraites {
public:
    bool dejaTraite(const std::string& event_id) override {
        return ids.contains(event_id);
    }

    void marquerTraite(const std::string& event_id) override {
        ids.insert(event_id);
    }

    std::set<std::string> ids;
};

class NotificationsMemoire final : public cleancodesport::NotifierParticipantsCoursAnnule {
public:
    void notifier(
        const std::string& event_id,
        const std::string& cours_id,
        const std::string& cours_intitule,
        const std::vector<std::string>& participants_ids) override {
        (void)event_id;
        (void)cours_id;
        (void)cours_intitule;
        if (echec_premier_appel) {
            echec_premier_appel = false;
            throw std::runtime_error("notification indisponible");
        }
        for (const auto& participant_id : participants_ids) {
            destinataires.insert(participant_id);
            ++nombre_notifications;
        }
    }

    bool echec_premier_appel = false;
    int nombre_notifications = 0;
    std::set<std::string> destinataires;
};

}

int main() {
    RegistreMemoire registre;
    NotificationsMemoire notifications;
    cleancodesport::TraiterCoursAnnule traitement(registre, notifications);
    const nlohmann::json event{
        {"eventId", "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"},
        {"coursId", "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb"},
        {"coursIntitule", "Yoga"},
        {"inscritsIds", nlohmann::json::array({
            "cccccccc-cccc-4ccc-8ccc-cccccccccccc"})},
        {"listeAttenteIds", nlohmann::json::array({
            "dddddddd-dddd-4ddd-8ddd-dddddddddddd"})},
    };

    if (!traitement.executer(event) || traitement.executer(event)
        || notifications.nombre_notifications != 2 || registre.ids.size() != 1) {
        std::cerr << "Une double livraison doit notifier chaque destinataire une seule fois"
                  << std::endl;
        return EXIT_FAILURE;
    }

    auto rejouable = event;
    rejouable["eventId"] = "eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee";
    notifications.echec_premier_appel = true;
    try {
        traitement.executer(rejouable);
        std::cerr << "La notification aurait dû échouer" << std::endl;
        return EXIT_FAILURE;
    } catch (const std::runtime_error&) {
        if (registre.ids.contains(rejouable["eventId"].get<std::string>())) {
            std::cerr << "Un événement ne doit être marqué qu'après les notifications"
                      << std::endl;
            return EXIT_FAILURE;
        }
    }

    if (!traitement.executer(rejouable)
        || traitement.executer(rejouable)
        || notifications.nombre_notifications != 4) {
        std::cerr << "Un échec de notification doit laisser l'événement rejouable"
                  << std::endl;
        return EXIT_FAILURE;
    }

    NotificationsMemoire notifications_sans_panne;
    cleancodesport::NotificationCoursAnnuleAvecPannes notifications_avec_panne(
        notifications_sans_panne,
        1.0);
    try {
        notifications_avec_panne.notifier(
            "ffffffff-ffff-4fff-8fff-ffffffffffff",
            "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb",
            "Yoga",
            {"cccccccc-cccc-4ccc-8ccc-cccccccccccc"});
        std::cerr << "Le taux de panne à 1 doit toujours simuler une panne" << std::endl;
        return EXIT_FAILURE;
    } catch (const std::runtime_error&) {
        if (notifications_sans_panne.nombre_notifications != 0) {
            std::cerr << "La panne simulée doit arriver avant l'effet de notification"
                      << std::endl;
            return EXIT_FAILURE;
        }
    }

    std::cout << "Cas d'usage CoursAnnule : OK" << std::endl;
    return EXIT_SUCCESS;
}
