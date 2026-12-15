#include "event_contract.hpp"

#include <cstdlib>
#include <iostream>
#include <string>

namespace {

void require_valid(const nlohmann::json& event) {
    std::string reason;
    if (!cleancodesport::validate_place_liberee_event(event, reason)) {
        std::cerr << "Événement valide refusé : " << reason << std::endl;
        std::exit(1);
    }
}

void require_invalid(const nlohmann::json& event) {
    std::string reason;
    if (cleancodesport::validate_place_liberee_event(event, reason)) {
        std::cerr << "Événement invalide accepté" << std::endl;
        std::exit(1);
    }
}

void require_valid_annulation(const nlohmann::json& event) {
    std::string reason;
    if (!cleancodesport::validate_cours_annule_event(event, reason)) {
        std::cerr << "Événement CoursAnnule valide refusé : " << reason << std::endl;
        std::exit(1);
    }
}

void require_invalid_annulation(const nlohmann::json& event) {
    std::string reason;
    if (cleancodesport::validate_cours_annule_event(event, reason)) {
        std::cerr << "Événement CoursAnnule invalide accepté" << std::endl;
        std::exit(1);
    }
}

}

int main() {
    const nlohmann::json valid{
        {"eventId", "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"},
        {"occurredAt", "2026-12-14T17:00:00+00:00"},
        {"coursId", "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb"},
        {"coursIntitule", "Yoga"},
        {"participantLibereId", "cccccccc-cccc-4ccc-8ccc-cccccccccccc"},
        {"premierEnAttenteId", "dddddddd-dddd-4ddd-8ddd-dddddddddddd"},
    };

    require_valid(valid);

    auto no_waiting_participant = valid;
    no_waiting_participant["premierEnAttenteId"] = nullptr;
    require_valid(no_waiting_participant);

    auto missing_field = valid;
    missing_field.erase("participantLibereId");
    require_invalid(missing_field);

    auto extra_field = valid;
    extra_field["unexpected"] = true;
    require_invalid(extra_field);

    auto invalid_uuid = valid;
    invalid_uuid["eventId"] = "not-a-uuid";
    require_invalid(invalid_uuid);

    auto invalid_date = valid;
    invalid_date["occurredAt"] = "yesterday";
    require_invalid(invalid_date);

    auto invalid_calendar_date = valid;
    invalid_calendar_date["occurredAt"] = "2026-13-40T25:00:00+99:99";
    require_invalid(invalid_calendar_date);

    auto invalid_waiting_participant = valid;
    invalid_waiting_participant["premierEnAttenteId"] = "not-a-uuid";
    require_invalid(invalid_waiting_participant);

    const nlohmann::json annulation{
        {"eventId", "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"},
        {"occurredAt", "2026-12-14T17:00:00+00:00"},
        {"coursId", "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb"},
        {"coursIntitule", "Yoga"},
        {"inscritsIds", nlohmann::json::array({
            "cccccccc-cccc-4ccc-8ccc-cccccccccccc"})},
        {"listeAttenteIds", nlohmann::json::array()},
    };
    require_valid_annulation(annulation);

    auto annulation_invalid_uuid = annulation;
    annulation_invalid_uuid["listeAttenteIds"] = nlohmann::json::array({"not-a-uuid"});
    require_invalid_annulation(annulation_invalid_uuid);

    auto annulation_duplicate = annulation;
    annulation_duplicate["inscritsIds"] = nlohmann::json::array({
        "cccccccc-cccc-4ccc-8ccc-cccccccccccc",
        "cccccccc-cccc-4ccc-8ccc-cccccccccccc"});
    require_invalid_annulation(annulation_duplicate);

    std::cout << "Validation des contrats PlaceLiberee et CoursAnnule : OK" << std::endl;
    return 0;
}
