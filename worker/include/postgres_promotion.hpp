#pragma once

#include "place_liberee_handler.hpp"
#include "cours_annule_handler.hpp"

#include <libpq-fe.h>

#include <optional>
#include <string>

namespace cleancodesport {

class PromotionListeAttentePostgres final : public PromotionListeAttente, public RegistreEvenementsTraites {
public:
    explicit PromotionListeAttentePostgres(const std::string& connection_string);
    ~PromotionListeAttentePostgres() override;

    PromotionListeAttentePostgres(const PromotionListeAttentePostgres&) = delete;
    PromotionListeAttentePostgres& operator=(const PromotionListeAttentePostgres&) = delete;

    Resultat promouvoirPremier(
        const std::string& event_id,
        const std::string& cours_id) override;
    bool dejaTraite(const std::string& event_id) override;
    void marquerTraite(const std::string& event_id) override;

private:
    PGconn* connection_;
};

}
