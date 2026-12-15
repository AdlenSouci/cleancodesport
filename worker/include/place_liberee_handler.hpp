#pragma once

#include <nlohmann/json.hpp>

#include <optional>
#include <string>

namespace cleancodesport {

class PromotionListeAttente {
public:
    virtual ~PromotionListeAttente() = default;
    struct Resultat {
        bool evenement_deja_traite;
        std::optional<std::string> participant_promu;
    };

    virtual Resultat promouvoirPremier(
        const std::string& event_id,
        const std::string& cours_id) = 0;
};

class TraiterPlaceLiberee {
public:
    explicit TraiterPlaceLiberee(PromotionListeAttente& promotion);
    PromotionListeAttente::Resultat executer(const nlohmann::json& event);

private:
    PromotionListeAttente& promotion_;
};

}
