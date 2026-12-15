#pragma once

#include <nlohmann/json.hpp>

#include <string>

namespace cleancodesport {

bool validate_place_liberee_event(const nlohmann::json& event, std::string& reason);
bool validate_cours_annule_event(const nlohmann::json& event, std::string& reason);

}
