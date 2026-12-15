#pragma once

#include "cours_annule_handler.hpp"
#include "place_liberee_handler.hpp"

#include <cstdint>
#include <string>

namespace cleancodesport {

class RabbitMqWorker {
public:
    RabbitMqWorker(
        std::string host,
        int port,
        std::string user,
        std::string password,
        std::string vhost,
        TraiterPlaceLiberee& traitement_place_liberee,
        TraiterCoursAnnule& traitement_cours_annule);
    ~RabbitMqWorker();

    RabbitMqWorker(const RabbitMqWorker&) = delete;
    RabbitMqWorker& operator=(const RabbitMqWorker&) = delete;

    void run();

private:
    void check_reply(const void* response, const char* operation);
    void declare_topology();
    void publish_confirmed(
        const std::string& routing_key,
        const std::string& body,
        const std::string& message_id,
        unsigned int attempt,
        const std::string& reject_reason = {},
        const std::string& original_routing_key = {});
    void reject_message(
        const std::string& body,
        const std::string& reason,
        const std::string& message_id,
        unsigned int attempt,
        const std::string& original_routing_key);
    void retry_message(
        const std::string& body,
        const std::string& message_id,
        unsigned int current_attempt,
        const std::string& original_routing_key);
    void acknowledge_message(std::uint64_t delivery_tag);

    std::string host_;
    int port_;
    std::string user_;
    std::string password_;
    std::string vhost_;
    TraiterPlaceLiberee& traitement_place_liberee_;
    TraiterCoursAnnule& traitement_cours_annule_;
    void* connection_;
    int channel_;
};

}
