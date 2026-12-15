#include "retry_policy.hpp"

#include <cstdlib>
#include <iostream>

int main() {
    const auto first = cleancodesport::retry_after_failure(1);
    if (!first || first->next_attempt != 2 || first->delay_ms != 1000
        || first->queue != "sport.place.liberee.retry.1s") {
        std::cerr << "Le premier retry doit attendre 1 seconde" << std::endl;
        return EXIT_FAILURE;
    }

    const auto fourth = cleancodesport::retry_after_failure(4);
    if (!fourth || fourth->next_attempt != 5 || fourth->delay_ms != 8000
        || fourth->queue != "sport.place.liberee.retry.8s") {
        std::cerr << "Le quatrième retry doit attendre 8 secondes" << std::endl;
        return EXIT_FAILURE;
    }

    if (cleancodesport::retry_after_failure(5)
        || cleancodesport::retry_after_failure(0)) {
        std::cerr << "Aucun retry ne doit être planifié hors des tentatives 1 à 4"
                  << std::endl;
        return EXIT_FAILURE;
    }
    const auto cancel_retry = cleancodesport::retry_after_failure(1, "sport.cours.annule");
    if (!cancel_retry || cancel_retry->queue != "sport.cours.annule.retry.1s") {
        std::cerr << "Le retry CoursAnnule doit utiliser sa file dédiée" << std::endl;
        return EXIT_FAILURE;
    }

    std::cout << "Politique de retry exponentiel : OK" << std::endl;
    return EXIT_SUCCESS;
}
