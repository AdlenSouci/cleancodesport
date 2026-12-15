#pragma once

#include <cmath>
#include <random>
#include <stdexcept>

namespace cleancodesport {

class PanneAleatoire {
public:
    explicit PanneAleatoire(double taux)
        : generator_(std::random_device{}()),
          failure_(valider(taux)) {
    }

    bool operator()() {
        return failure_(generator_);
    }

private:
    static double valider(double taux) {
        if (!std::isfinite(taux) || taux < 0.0 || taux > 1.0) {
            throw std::invalid_argument("WORKER_FAILURE_RATE doit être compris entre 0 et 1");
        }
        return taux;
    }

    std::mt19937 generator_;
    std::bernoulli_distribution failure_;
};

}
