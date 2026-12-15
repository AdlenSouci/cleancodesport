#include "place_liberee_handler.hpp"

#include <iostream>

namespace cleancodesport {

TraiterPlaceLiberee::TraiterPlaceLiberee(PromotionListeAttente& promotion)
    : promotion_(promotion) {
}

PromotionListeAttente::Resultat TraiterPlaceLiberee::executer(const nlohmann::json& event) {
    const std::string event_id = event.at("eventId").get<std::string>();
    const std::string cours_id = event.at("coursId").get<std::string>();
    const auto resultat = promotion_.promouvoirPremier(event_id, cours_id);

    if (resultat.evenement_deja_traite) {
        std::cout << "Doublon ignoré : eventId=" << event_id << std::endl;
    } else if (resultat.participant_promu) {
        std::cout << "Place libérée traitée : eventId=" << event_id
                  << " coursId=" << cours_id
                  << " participantPromu=" << *resultat.participant_promu << std::endl;
    } else {
        std::cout << "Place libérée traitée sans promotion : eventId=" << event_id
                  << " coursId=" << cours_id << std::endl;
    }

    return resultat;
}

}
