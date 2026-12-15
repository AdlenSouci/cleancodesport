#include "promotion_avec_pannes.hpp"

#include <stdexcept>

namespace cleancodesport {

PromotionAvecPannesAleatoires::PromotionAvecPannesAleatoires(
    PromotionListeAttente& delegate,
    double failure_rate)
    : delegate_(delegate),
      panne_(failure_rate) {
}

PromotionListeAttente::Resultat PromotionAvecPannesAleatoires::promouvoirPremier(
    const std::string& event_id,
    const std::string& cours_id) {
    if (panne_()) {
        throw std::runtime_error("Panne simulée avant la promotion PostgreSQL");
    }
    return delegate_.promouvoirPremier(event_id, cours_id);
}

}
