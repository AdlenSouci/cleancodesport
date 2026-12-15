#include "rabbitmq_worker.hpp"

#include "event_contract.hpp"

#include <amqp.h>
#include <amqp_framing.h>
#include <amqp_tcp_socket.h>
#include <nlohmann/json.hpp>

#include <cstdlib>
#include <iostream>
#include <stdexcept>
#include <string>
#include <utility>

namespace cleancodesport {
namespace {

constexpr int kChannel = 1;
constexpr char kExchange[] = "sport.evenements";
constexpr char kMainQueue[] = "sport.place.liberee.q";
constexpr char kRoutingKey[] = "sport.place.liberee";
constexpr char kRejectQueue[] = "sport.evenements.rejet";
constexpr char kRejectRoutingKey[] = "sport.evenements.rejet";

std::string amqp_bytes_to_string(amqp_bytes_t bytes) {
    if (bytes.len == 0) {
        return {};
    }
    return std::string(static_cast<const char*>(bytes.bytes), bytes.len);
}

void check_rpc_reply(amqp_connection_state_t connection, const char* operation) {
    const amqp_rpc_reply_t reply = amqp_get_rpc_reply(connection);
    if (reply.reply_type != AMQP_RESPONSE_NORMAL) {
        throw std::runtime_error(std::string(operation) + " a échoué (réponse AMQP "
            + std::to_string(reply.reply_type) + ")");
    }
}

}  

RabbitMqWorker::RabbitMqWorker(
    std::string host,
    int port,
    std::string user,
    std::string password,
    std::string vhost,
    TraiterPlaceLiberee& traitement)
    : host_(std::move(host)),
      port_(port),
      user_(std::move(user)),
      password_(std::move(password)),
      vhost_(std::move(vhost)),
      traitement_(traitement),
      connection_(amqp_new_connection()),
      channel_(kChannel) {
    if (connection_ == nullptr) {
        throw std::runtime_error("Impossible de créer la connexion RabbitMQ");
    }

    auto* connection = static_cast<amqp_connection_state_t>(connection_);
    amqp_socket_t* socket = amqp_tcp_socket_new(connection);
    if (socket == nullptr) {
        amqp_destroy_connection(connection);
        connection_ = nullptr;
        throw std::runtime_error("Impossible de créer le socket RabbitMQ");
    }

    const int socket_status = amqp_socket_open(socket, host_.c_str(), port_);
    if (socket_status != AMQP_STATUS_OK) {
        amqp_destroy_connection(connection);
        connection_ = nullptr;
        throw std::runtime_error("Connexion TCP RabbitMQ impossible : "
            + std::string(amqp_error_string2(socket_status)));
    }

    amqp_rpc_reply_t login_reply = amqp_login(
        connection,
        vhost_.c_str(),
        0,
        131072,
        0,
        AMQP_SASL_METHOD_PLAIN,
        user_.c_str(),
        password_.c_str());
    if (login_reply.reply_type != AMQP_RESPONSE_NORMAL) {
        amqp_destroy_connection(connection);
        connection_ = nullptr;
        throw std::runtime_error("Authentification RabbitMQ impossible");
    }

    amqp_channel_open(connection, channel_);
    check_rpc_reply(connection, "Ouverture du canal RabbitMQ");
    const auto* confirm_response = amqp_confirm_select(connection, channel_);
    if (confirm_response == nullptr) {
        const amqp_rpc_reply_t reply = amqp_get_rpc_reply(connection);
        amqp_destroy_connection(connection);
        connection_ = nullptr;
        throw std::runtime_error("Impossible d'activer les confirmations RabbitMQ (réponse "
            + std::to_string(reply.reply_type) + ")");
    }
    check_reply(confirm_response, "Activation des confirmations RabbitMQ");
    declare_topology();
}

RabbitMqWorker::~RabbitMqWorker() {
    if (connection_ != nullptr) {
        auto* connection = static_cast<amqp_connection_state_t>(connection_);
        amqp_channel_close(connection, channel_, AMQP_REPLY_SUCCESS);
        amqp_connection_close(connection, AMQP_REPLY_SUCCESS);
        amqp_destroy_connection(connection);
    }
}

void RabbitMqWorker::check_reply(const void* response, const char* operation) {
    if (response == nullptr) {
        const amqp_rpc_reply_t reply = amqp_get_rpc_reply(
            static_cast<amqp_connection_state_t>(connection_));
        throw std::runtime_error(std::string(operation) + " a échoué (réponse AMQP "
            + std::to_string(reply.reply_type) + ")");
    }
    check_rpc_reply(static_cast<amqp_connection_state_t>(connection_), operation);
}

void RabbitMqWorker::declare_topology() {
    auto* connection = static_cast<amqp_connection_state_t>(connection_);

    check_reply(
        amqp_exchange_declare(
            connection,
            channel_,
            amqp_cstring_bytes(kExchange),
            amqp_cstring_bytes("topic"),
            0,
            1,
            0,
            0,
            amqp_empty_table),
        "Déclaration de l'exchange");

    check_reply(
        amqp_queue_declare(
            connection,
            channel_,
            amqp_cstring_bytes(kMainQueue),
            0,
            1,
            0,
            0,
            amqp_empty_table),
        "Déclaration de la file principale");
    check_reply(
        amqp_queue_bind(
            connection,
            channel_,
            amqp_cstring_bytes(kMainQueue),
            amqp_cstring_bytes(kExchange),
            amqp_cstring_bytes(kRoutingKey),
            amqp_empty_table),
        "Liaison de la file principale");

    check_reply(
        amqp_queue_declare(
            connection,
            channel_,
            amqp_cstring_bytes(kRejectQueue),
            0,
            1,
            0,
            0,
            amqp_empty_table),
        "Déclaration de la file de rejet");
    check_reply(
        amqp_queue_bind(
            connection,
            channel_,
            amqp_cstring_bytes(kRejectQueue),
            amqp_cstring_bytes(kExchange),
            amqp_cstring_bytes(kRejectRoutingKey),
            amqp_empty_table),
        "Liaison de la file de rejet");

    std::cout << "Worker prêt : consommation de " << kMainQueue << std::endl;
}

void RabbitMqWorker::reject_message(
    const std::string& body,
    const std::string& reason,
    const std::string& message_id) {
    auto* connection = static_cast<amqp_connection_state_t>(connection_);
    amqp_table_entry_t headers[2]{};
    headers[0].key = amqp_cstring_bytes("x-original-routing-key");
    headers[0].value.kind = AMQP_FIELD_KIND_UTF8;
    headers[0].value.value.bytes = amqp_cstring_bytes(kRoutingKey);
    headers[1].key = amqp_cstring_bytes("x-reject-reason");
    headers[1].value.kind = AMQP_FIELD_KIND_UTF8;
    headers[1].value.value.bytes = amqp_cstring_bytes(reason.c_str());

    amqp_basic_properties_t properties{};
    properties._flags = AMQP_BASIC_CONTENT_TYPE_FLAG
        | AMQP_BASIC_DELIVERY_MODE_FLAG
        | AMQP_BASIC_HEADERS_FLAG;
    properties.content_type = amqp_cstring_bytes("application/json");
    properties.delivery_mode = 2;
    properties.headers.num_entries = 2;
    properties.headers.entries = headers;
    if (!message_id.empty()) {
        properties._flags |= AMQP_BASIC_MESSAGE_ID_FLAG;
        properties.message_id = amqp_cstring_bytes(message_id.c_str());
    }

    const int publish_status = amqp_basic_publish(
        connection,
        channel_,
        amqp_cstring_bytes(""),
        amqp_cstring_bytes(kRejectQueue),
        0,
        0,
        &properties,
        amqp_bytes_t{body.size(), const_cast<char*>(body.data())});
    if (publish_status != AMQP_STATUS_OK) {
        throw std::runtime_error("Publication vers la file de rejet impossible : "
            + std::string(amqp_error_string2(publish_status)));
    }

    amqp_frame_t frame{};
    const int frame_status = amqp_simple_wait_frame(connection, &frame);
    if (frame_status != AMQP_STATUS_OK) {
        throw std::runtime_error("Confirmation de rejet non reçue : "
            + std::string(amqp_error_string2(frame_status)));
    }
    if (frame.frame_type != AMQP_FRAME_METHOD || frame.payload.method.id != AMQP_BASIC_ACK_METHOD) {
        throw std::runtime_error("RabbitMQ n'a pas confirmé le transfert vers la file de rejet");
    }

    std::cout << "Message rejeté (" << reason << ")" << std::endl;
}

void RabbitMqWorker::acknowledge_message(std::uint64_t delivery_tag) {
    auto* connection = static_cast<amqp_connection_state_t>(connection_);
    const int status = amqp_basic_ack(connection, channel_, delivery_tag, 0);
    if (status != AMQP_STATUS_OK) {
        throw std::runtime_error("Acquittement RabbitMQ impossible : "
            + std::string(amqp_error_string2(status)));
    }
}

void RabbitMqWorker::run() {
    auto* connection = static_cast<amqp_connection_state_t>(connection_);
    check_reply(
        amqp_basic_consume(
            connection,
            channel_,
            amqp_cstring_bytes(kMainQueue),
            amqp_empty_bytes,
            0,
            0,
            0,
            amqp_empty_table),
        "Démarrage du consommateur");

    while (true) {
        amqp_envelope_t envelope{};
        const amqp_rpc_reply_t reply = amqp_consume_message(connection, &envelope, nullptr, 0);
        if (reply.reply_type != AMQP_RESPONSE_NORMAL) {
            throw std::runtime_error("Réception RabbitMQ interrompue (réponse AMQP "
                + std::to_string(reply.reply_type) + ")");
        }

        const std::string body = amqp_bytes_to_string(envelope.message.body);
        const std::string message_id =
            envelope.message.properties._flags & AMQP_BASIC_MESSAGE_ID_FLAG
            ? amqp_bytes_to_string(envelope.message.properties.message_id)
            : std::string{};
        try {
            const auto event = nlohmann::json::parse(body);
            std::string reason;
            if (!validate_place_liberee_event(event, reason)) {
                reject_message(body, reason, message_id);
                acknowledge_message(envelope.delivery_tag);
                amqp_destroy_envelope(&envelope);
                continue;
            }

            traitement_.executer(event);
            acknowledge_message(envelope.delivery_tag);
        } catch (const nlohmann::json::exception& exception) {
            reject_message(body, std::string("JSON invalide : ") + exception.what(), message_id);
            acknowledge_message(envelope.delivery_tag);
        } catch (...) {
            amqp_destroy_envelope(&envelope);
            throw;
        }
        amqp_destroy_envelope(&envelope);
    }
}

} 
