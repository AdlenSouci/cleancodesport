#include "promotion_avec_pannes.hpp"

#include <cstdlib>
#include <iostream>
#include <optional>
#include <stdexcept>
#include <string>

namespace {

class PromotionMemoire final : public cleancodesport::PromotionListeAttente {
public:
    Resultat promouvoirPremier(const std::string&, const std::string&) override {
        ++appels;
        return {false, "participant-promu"};
    }

    int appels = 0;
};

}

int main() {
    PromotionMemoire delegate;
    cleancodesport::PromotionAvecPannesAleatoires sans_panne(delegate, 0.0);
    const auto resultat = sans_panne.promouvoirPremier("event", "cours");
    if (resultat.participant_promu != "participant-promu" || delegate.appels != 1) {
        std::cerr << "Le taux zéro doit déléguer la promotion" << std::endl;
        return EXIT_FAILURE;
    }

    cleancodesport::PromotionAvecPannesAleatoires toujours_en_panne(delegate, 1.0);
    try {
        toujours_en_panne.promouvoirPremier("event", "cours");
        std::cerr << "Le taux un doit simuler une panne" << std::endl;
        return EXIT_FAILURE;
    } catch (const std::runtime_error&) {
        if (delegate.appels != 1) {
            std::cerr << "Une panne simulée ne doit pas appeler le stockage" << std::endl;
            return EXIT_FAILURE;
        }
    }

    try {
        cleancodesport::PromotionAvecPannesAleatoires taux_invalide(delegate, 1.1);
        std::cerr << "Un taux hors limites doit être refusé" << std::endl;
        return EXIT_FAILURE;
    } catch (const std::invalid_argument&) {
    }

    std::cout << "Décorateur de panne simulée : OK" << std::endl;
    return EXIT_SUCCESS;
}
