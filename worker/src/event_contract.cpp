#include "event_contract.hpp"

#include <chrono>
#include <regex>
#include <set>

namespace cleancodesport {
namespace {

const std::regex uuid_pattern(
    R"(^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$)");
const std::regex date_time_pattern(
    R"(^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(\.[0-9]+)?(Z|[+-][0-9]{2}:[0-9]{2})$)");
const std::set<std::string> required_fields{
    "eventId",
    "occurredAt",
    "coursId",
    "coursIntitule",
    "participantLibereId",
    "premierEnAttenteId"};
const std::set<std::string> required_cours_annule_fields{
    "eventId",
    "occurredAt",
    "coursId",
    "coursIntitule",
    "inscritsIds",
    "listeAttenteIds"};

bool is_uuid(const nlohmann::json& value) {
    return value.is_string() && std::regex_match(value.get_ref<const std::string&>(), uuid_pattern);
}

bool is_iso_datetime(const nlohmann::json& value) {
    if (!value.is_string()) {
        return false;
    }

    std::smatch parts;
    const std::string& text = value.get_ref<const std::string&>();
    if (!std::regex_match(text, parts, date_time_pattern)) {
        return false;
    }

    const int year = std::stoi(parts[1].str());
    const unsigned month = static_cast<unsigned>(std::stoul(parts[2].str()));
    const unsigned day = static_cast<unsigned>(std::stoul(parts[3].str()));
    const unsigned hour = static_cast<unsigned>(std::stoul(parts[4].str()));
    const unsigned minute = static_cast<unsigned>(std::stoul(parts[5].str()));
    const unsigned second = static_cast<unsigned>(std::stoul(parts[6].str()));
    const std::chrono::year_month_day date{
        std::chrono::year{year},
        std::chrono::month{month},
        std::chrono::day{day}};
    if (!date.ok() || hour > 23 || minute > 59 || second > 59) {
        return false;
    }

    const std::string zone = parts[8].str();
    if (zone != "Z") {
        const unsigned offset_hour = static_cast<unsigned>(std::stoul(zone.substr(1, 2)));
        const unsigned offset_minute = static_cast<unsigned>(std::stoul(zone.substr(4, 2)));
        if (offset_hour > 23 || offset_minute > 59) {
            return false;
        }
    }
    return true;
}

}

bool validate_place_liberee_event(const nlohmann::json& event, std::string& reason) {
    if (!event.is_object()) {
        reason = "le corps doit être un objet JSON";
        return false;
    }

    for (const auto& field : required_fields) {
        if (!event.contains(field)) {
            reason = "champ obligatoire absent : " + field;
            return false;
        }
    }

    if (event.size() != required_fields.size()) {
        reason = "le corps contient un champ non prévu par le contrat";
        return false;
    }

    if (!is_uuid(event["eventId"])) {
        reason = "eventId doit être un UUID";
        return false;
    }
    if (!is_iso_datetime(event["occurredAt"])) {
        reason = "occurredAt doit être une date ISO 8601 avec fuseau";
        return false;
    }
    if (!is_uuid(event["coursId"])) {
        reason = "coursId doit être un UUID";
        return false;
    }
    if (!event["coursIntitule"].is_string()
        || event["coursIntitule"].get_ref<const std::string&>().empty()
        || event["coursIntitule"].get_ref<const std::string&>().size() > 200) {
        reason = "coursIntitule doit contenir entre 1 et 200 caractères";
        return false;
    }
    if (!is_uuid(event["participantLibereId"])) {
        reason = "participantLibereId doit être un UUID";
        return false;
    }
    if (!event["premierEnAttenteId"].is_null() && !is_uuid(event["premierEnAttenteId"])) {
        reason = "premierEnAttenteId doit être un UUID ou null";
        return false;
    }

    reason.clear();
    return true;
}

bool validate_cours_annule_event(const nlohmann::json& event, std::string& reason) {
    if (!event.is_object()) {
        reason = "le corps doit être un objet JSON";
        return false;
    }

    for (const auto& field : required_cours_annule_fields) {
        if (!event.contains(field)) {
            reason = "champ obligatoire absent : " + field;
            return false;
        }
    }
    if (event.size() != required_cours_annule_fields.size()) {
        reason = "le corps contient un champ non prévu par le contrat";
        return false;
    }
    if (!is_uuid(event["eventId"])) {
        reason = "eventId doit être un UUID";
        return false;
    }
    if (!is_iso_datetime(event["occurredAt"])) {
        reason = "occurredAt doit être une date ISO 8601 avec fuseau";
        return false;
    }
    if (!is_uuid(event["coursId"])) {
        reason = "coursId doit être un UUID";
        return false;
    }
    if (!event["coursIntitule"].is_string()
        || event["coursIntitule"].get_ref<const std::string&>().empty()
        || event["coursIntitule"].get_ref<const std::string&>().size() > 200) {
        reason = "coursIntitule doit contenir entre 1 et 200 caractères";
        return false;
    }

    for (const char* field : {"inscritsIds", "listeAttenteIds"}) {
        if (!event[field].is_array()) {
            reason = std::string(field) + " doit être un tableau";
            return false;
        }
        std::set<std::string> participants;
        for (const auto& participant : event[field]) {
            if (!is_uuid(participant)) {
                reason = std::string(field) + " ne contient que des UUID";
                return false;
            }
            if (!participants.insert(participant.get<std::string>()).second) {
                reason = std::string(field) + " ne doit pas contenir de doublons";
                return false;
            }
        }
    }

    reason.clear();
    return true;
}

} 
