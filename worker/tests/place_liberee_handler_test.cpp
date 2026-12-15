#include "place_liberee_handler.hpp"

#include <cstdlib>
#include <iostream>
#include <optional>
#include <string>

namespace {

class PromotionMemoire final : public cleancodesport::PromotionListeAttente {
public:
    std::optional<std::string> promouvoirPremier(const std::string& cours_id) override {
        dernier_cours_id = cours_id;
        ++nombre_appels;
        return participant_a_promouvoir;
    }

    std::optional<std::string> participant_a_promouvoir;
    std::string dernier_cours_id;
    int nombre_appels = 0;
};

}

int main() {
    PromotionMemoire promotion;
    promotion.participant_a_promouvoir = "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb";
    cleancodesport::TraiterPlaceLiberee traitement(promotion);
    const nlohmann::json event{
        {"eventId", "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"},
        {"coursId", "cccccccc-cccc-4ccc-8ccc-cccccccccccc"},
    };

    const auto participant = traitement.executer(event);
    if (participant != promotion.participant_a_promouvoir
        || promotion.nombre_appels != 1
        || promotion.dernier_cours_id != event["coursId"]) {
        std::cerr << "Le cas d'usage n'a pas demandé la promotion pour le bon cours"
                  << std::endl;
        return EXIT_FAILURE;
    }

    promotion.participant_a_promouvoir.reset();
    const auto aucune_promotion = traitement.executer(event);
    if (aucune_promotion || promotion.nombre_appels != 2) {
        std::cerr << "Le cas d'usage n'a pas géré une file d'attente vide"
                  << std::endl;
        return EXIT_FAILURE;
    }

    std::cout << "Cas d'usage PlaceLiberee : OK" << std::endl;
    return EXIT_SUCCESS;
}
