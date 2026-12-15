#include "place_liberee_handler.hpp"

#include <cstdlib>
#include <iostream>
#include <optional>
#include <set>
#include <string>
#include <stdexcept>

namespace {

class PromotionMemoire final : public cleancodesport::PromotionListeAttente {
public:
    Resultat promouvoirPremier(
        const std::string& event_id,
        const std::string& cours_id) override {
        ++nombre_appels;
        dernier_cours_id = cours_id;
        if (echec_premier_traitement) {
            echec_premier_traitement = false;
            throw std::runtime_error("effet indisponible");
        }
        if (evenements_traites.contains(event_id)) {
            return {true, std::nullopt};
        }
        evenements_traites.insert(event_id);
        ++nombre_effets;
        return {false, participant_a_promouvoir};
    }

    std::optional<std::string> participant_a_promouvoir;
    std::string dernier_cours_id;
    int nombre_appels = 0;
    int nombre_effets = 0;
    bool echec_premier_traitement = false;
    std::set<std::string> evenements_traites;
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

    const auto premier_resultat = traitement.executer(event);
    const auto doublon = traitement.executer(event);
    if (premier_resultat.participant_promu != promotion.participant_a_promouvoir
        || !doublon.evenement_deja_traite
        || promotion.nombre_appels != 2
        || promotion.nombre_effets != 1
        || promotion.dernier_cours_id != event["coursId"]) {
        std::cerr << "Une double livraison doit produire une seule promotion"
                  << std::endl;
        return EXIT_FAILURE;
    }

    const nlohmann::json nouvel_evenement{
        {"eventId", "eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee"},
        {"coursId", "cccccccc-cccc-4ccc-8ccc-cccccccccccc"},
    };
    promotion.echec_premier_traitement = true;
    try {
        traitement.executer(nouvel_evenement);
        std::cerr << "L'échec simulé de l'effet aurait dû remonter" << std::endl;
        return EXIT_FAILURE;
    } catch (const std::runtime_error&) {
        if (promotion.evenements_traites.contains(
                nouvel_evenement["eventId"].get<std::string>())) {
            std::cerr << "Un effet échoué ne doit pas marquer l'événement comme traité"
                      << std::endl;
            return EXIT_FAILURE;
        }
    }

    const auto rejoue = traitement.executer(nouvel_evenement);
    if (rejoue.evenement_deja_traite || promotion.nombre_effets != 2) {
        std::cerr << "L'événement doit rester rejouable après un échec de l'effet"
                  << std::endl;
        return EXIT_FAILURE;
    }

    std::cout << "Cas d'usage PlaceLiberee : OK" << std::endl;
    return EXIT_SUCCESS;
}
