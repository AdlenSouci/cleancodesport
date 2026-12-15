#include "place_liberee_handler.hpp"

#include <iostream>

namespace cleancodesport {

TraiterPlaceLiberee::TraiterPlaceLiberee(PromotionListeAttente& promotion)
    : promotion_(promotion) {
}

std::optional<std::string> TraiterPlaceLiberee::executer(const nlohmann::json& event) {
    const std::string cours_id = event.at("coursId").get<std::string>();
    auto participant_promu = promotion_.promouvoirPremier(cours_id);

    if (participant_promu) {
        std::cout << "Place libérée traitée : eventId=" << event.at("eventId")
                  << " coursId=" << cours_id
                  << " participantPromu=" << *participant_promu << std::endl;
    } else {
        std::cout << "Place libérée traitée sans promotion : eventId=" << event.at("eventId")
                  << " coursId=" << cours_id << std::endl;
    }

    return participant_promu;
}

}
