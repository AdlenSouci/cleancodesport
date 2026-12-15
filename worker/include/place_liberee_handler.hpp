#pragma once

#include <nlohmann/json.hpp>

#include <optional>
#include <string>

namespace cleancodesport {

class PromotionListeAttente {
public:
    virtual ~PromotionListeAttente() = default;
    virtual std::optional<std::string> promouvoirPremier(const std::string& coursId) = 0;
};

class TraiterPlaceLiberee {
public:
    explicit TraiterPlaceLiberee(PromotionListeAttente& promotion);
    std::optional<std::string> executer(const nlohmann::json& event);

private:
    PromotionListeAttente& promotion_;
};

}
