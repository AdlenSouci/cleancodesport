#pragma once

#include "place_liberee_handler.hpp"

#include <libpq-fe.h>

#include <optional>
#include <string>

namespace cleancodesport {

class PromotionListeAttentePostgres final : public PromotionListeAttente {
public:
    explicit PromotionListeAttentePostgres(const std::string& connection_string);
    ~PromotionListeAttentePostgres() override;

    PromotionListeAttentePostgres(const PromotionListeAttentePostgres&) = delete;
    PromotionListeAttentePostgres& operator=(const PromotionListeAttentePostgres&) = delete;

    std::optional<std::string> promouvoirPremier(const std::string& cours_id) override;

private:
    PGconn* connection_;
};

}
