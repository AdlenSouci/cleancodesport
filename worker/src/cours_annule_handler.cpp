#include "cours_annule_handler.hpp"

#include <iostream>
#include <set>

namespace cleancodesport {

TraiterCoursAnnule::TraiterCoursAnnule(
    RegistreEvenementsTraites& registre,
    NotifierParticipantsCoursAnnule& notifications)
    : registre_(registre), notifications_(notifications) {
}

bool TraiterCoursAnnule::executer(const nlohmann::json& event) {
    const std::string event_id = event.at("eventId").get<std::string>();
    if (registre_.dejaTraite(event_id)) {
        std::cout << "Doublon CoursAnnule ignoré : eventId=" << event_id << std::endl;
        return false;
    }

    const std::string cours_id = event.at("coursId").get<std::string>();
    const std::string cours_intitule = event.at("coursIntitule").get<std::string>();
    std::set<std::string> participants_uniques;
    std::vector<std::string> destinataires;
    for (const auto& participant : event.at("inscritsIds")) {
        const std::string id = participant.get<std::string>();
        if (participants_uniques.insert(id).second) {
            destinataires.push_back(id);
        }
    }
    for (const auto& participant : event.at("listeAttenteIds")) {
        const std::string id = participant.get<std::string>();
        if (participants_uniques.insert(id).second) {
            destinataires.push_back(id);
        }
    }

    notifications_.notifier(event_id, cours_id, cours_intitule, destinataires);

    registre_.marquerTraite(event_id);
    std::cout << "CoursAnnule traité : eventId=" << event_id
              << " coursId=" << cours_id
              << " destinataires=" << destinataires.size() << std::endl;
    return true;
}

void NotificationCoursAnnuleJournal::notifier(
    const std::string& event_id,
    const std::string& cours_id,
    const std::string& cours_intitule,
    const std::vector<std::string>& participants_ids) {
    for (const auto& participant_id : participants_ids) {
        std::cout << "Notification d'annulation : eventId=" << event_id
                  << " coursId=" << cours_id
                  << " cours=" << cours_intitule
                  << " participantId=" << participant_id << std::endl;
    }
}

NotificationCoursAnnuleAvecPannes::NotificationCoursAnnuleAvecPannes(
    NotifierParticipantsCoursAnnule& delegate,
    double taux_echec)
    : delegate_(delegate), panne_(taux_echec) {
}

void NotificationCoursAnnuleAvecPannes::notifier(
    const std::string& event_id,
    const std::string& cours_id,
    const std::string& cours_intitule,
    const std::vector<std::string>& participants_ids) {
    if (panne_()) {
        throw std::runtime_error("Panne simulée lors de la notification du cours annulé");
    }
    delegate_.notifier(event_id, cours_id, cours_intitule, participants_ids);
}

}
