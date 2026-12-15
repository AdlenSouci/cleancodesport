#pragma once

#include <optional>
#include <string>

namespace cleancodesport {

inline constexpr unsigned int kMaxProcessingAttempts = 5;

struct RetrySchedule {
    unsigned int next_attempt;
    unsigned int delay_ms;
    std::string queue;
};

inline std::optional<RetrySchedule> retry_after_failure(
    unsigned int current_attempt,
    const std::string& routing_key = "sport.place.liberee") {
    switch (current_attempt) {
    case 1:
        return RetrySchedule{2, 1000, routing_key + ".retry.1s"};
    case 2:
        return RetrySchedule{3, 2000, routing_key + ".retry.2s"};
    case 3:
        return RetrySchedule{4, 4000, routing_key + ".retry.4s"};
    case 4:
        return RetrySchedule{5, 8000, routing_key + ".retry.8s"};
    default:
        return std::nullopt;
    }
}

}
