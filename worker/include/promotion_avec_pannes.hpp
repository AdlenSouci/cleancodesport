#pragma once

#include "panne_aleatoire.hpp"
#include "place_liberee_handler.hpp"

namespace cleancodesport {

class PromotionAvecPannesAleatoires final : public PromotionListeAttente {
public:
    PromotionAvecPannesAleatoires(PromotionListeAttente& delegate, double failure_rate);

    Resultat promouvoirPremier(
        const std::string& event_id,
        const std::string& cours_id) override;

private:
    PromotionListeAttente& delegate_;
    PanneAleatoire panne_;
};

}
