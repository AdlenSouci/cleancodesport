#include "rabbitmq_worker.hpp"

#include "event_contract.hpp"
#include "retry_policy.hpp"

#include <amqp.h>
#include <amqp_framing.h>
#include <amqp_tcp_socket.h>
#include <nlohmann/json.hpp>

#include <array>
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
constexpr char kCancelQueue[] = "sport.cours.annule.q";
constexpr char kCancelRoutingKey[] = "sport.cours.annule";
constexpr char kRejectQueue[] = "sport.evenements.rejet";
constexpr char kRejectRoutingKey[] = "sport.evenements.rejet";
constexpr std::array<int, 4> kRetryDelays{{1000, 2000, 4000, 8000}};

std::string amqp_bytes_to_string(amqp_bytes_t bytes) {
    if (bytes.len == 0) {
        return {};
    }
    return std::string(static_cast<const char*>(bytes.bytes), bytes.len);
}

unsigned int attempt_from_properties(const amqp_basic_properties_t& properties) {
    if ((properties._flags & AMQP_BASIC_HEADERS_FLAG) == 0) {
        return 1;
    }

    for (int index = 0; index < properties.headers.num_entries; ++index) {
        const auto& entry = properties.headers.entries[index];
        if (amqp_bytes_to_string(entry.key) != "x-attempt") {
            continue;
        }

        std::uint64_t attempt = 0;
        if (entry.value.kind == AMQP_FIELD_KIND_I32 && entry.value.value.i32 > 0) {
            attempt = static_cast<std::uint64_t>(entry.value.value.i32);
        } else if (entry.value.kind == AMQP_FIELD_KIND_I64 && entry.value.value.i64 > 0) {
            attempt = static_cast<std::uint64_t>(entry.value.value.i64);
        } else if (entry.value.kind == AMQP_FIELD_KIND_U32) {
            attempt = entry.value.value.u32;
        } else if (entry.value.kind == AMQP_FIELD_KIND_U64) {
            attempt = entry.value.value.u64;
        } else {
            throw std::invalid_argument("x-attempt doit être un entier positif");
        }

        if (attempt > kMaxProcessingAttempts) {
            throw std::invalid_argument("x-attempt dépasse le maximum de tentatives");
        }
        return static_cast<unsigned int>(attempt);
    }
    return 1;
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
    TraiterPlaceLiberee& traitement_place_liberee,
    TraiterCoursAnnule& traitement_cours_annule)
    : host_(std::move(host)),
      port_(port),
      user_(std::move(user)),
      password_(std::move(password)),
      vhost_(std::move(vhost)),
      traitement_place_liberee_(traitement_place_liberee),
      traitement_cours_annule_(traitement_cours_annule),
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

    for (const auto& [queue_name, routing_key] : std::array<std::pair<const char*, const char*>, 2>{{
             {kMainQueue, kRoutingKey},
             {kCancelQueue, kCancelRoutingKey}}}) {
        check_reply(
            amqp_queue_declare(
                connection,
                channel_,
                amqp_cstring_bytes(queue_name),
                0,
                1,
                0,
                0,
                amqp_empty_table),
            "Déclaration d'une file principale");
        check_reply(
            amqp_queue_bind(
                connection,
                channel_,
                amqp_cstring_bytes(queue_name),
                amqp_cstring_bytes(kExchange),
                amqp_cstring_bytes(routing_key),
                amqp_empty_table),
            "Liaison d'une file principale");
    }

    for (const auto& [routing_key, unused_queue] : std::array<std::pair<const char*, const char*>, 2>{{
             {kRoutingKey, kMainQueue},
             {kCancelRoutingKey, kCancelQueue}}}) {
        (void)unused_queue;
        for (const int delay_ms : kRetryDelays) {
            const std::string suffix = delay_ms == 1000 ? "1s"
                : delay_ms == 2000 ? "2s"
                : delay_ms == 4000 ? "4s" : "8s";
            const std::string retry_name = std::string(routing_key) + ".retry." + suffix;
            amqp_table_entry_t arguments_entries[3]{};
            arguments_entries[0].key = amqp_cstring_bytes("x-message-ttl");
            arguments_entries[0].value.kind = AMQP_FIELD_KIND_I32;
            arguments_entries[0].value.value.i32 = delay_ms;
            arguments_entries[1].key = amqp_cstring_bytes("x-dead-letter-exchange");
            arguments_entries[1].value.kind = AMQP_FIELD_KIND_UTF8;
            arguments_entries[1].value.value.bytes = amqp_cstring_bytes(kExchange);
            arguments_entries[2].key = amqp_cstring_bytes("x-dead-letter-routing-key");
            arguments_entries[2].value.kind = AMQP_FIELD_KIND_UTF8;
            arguments_entries[2].value.value.bytes = amqp_cstring_bytes(routing_key);
            amqp_table_t arguments{};
            arguments.num_entries = 3;
            arguments.entries = arguments_entries;

            check_reply(
                amqp_queue_declare(
                    connection,
                    channel_,
                    amqp_cstring_bytes(retry_name.c_str()),
                    0,
                    1,
                    0,
                    0,
                    arguments),
                "Déclaration d'une file de retry");
            check_reply(
                amqp_queue_bind(
                    connection,
                    channel_,
                    amqp_cstring_bytes(retry_name.c_str()),
                    amqp_cstring_bytes(kExchange),
                    amqp_cstring_bytes(retry_name.c_str()),
                    amqp_empty_table),
                "Liaison d'une file de retry");
        }
    }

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

    std::cout << "Worker prêt : consommation de " << kMainQueue
              << " et " << kCancelQueue << std::endl;
}

void RabbitMqWorker::publish_confirmed(
    const std::string& routing_key,
    const std::string& body,
    const std::string& message_id,
    unsigned int attempt,
    const std::string& reject_reason,
    const std::string& original_routing_key) {
    auto* connection = static_cast<amqp_connection_state_t>(connection_);
    amqp_table_entry_t headers[3]{};
    headers[0].key = amqp_cstring_bytes("x-attempt");
    headers[0].value.kind = AMQP_FIELD_KIND_I32;
    headers[0].value.value.i32 = static_cast<std::int32_t>(attempt);

    amqp_basic_properties_t properties{};
    properties._flags = AMQP_BASIC_CONTENT_TYPE_FLAG
        | AMQP_BASIC_DELIVERY_MODE_FLAG
        | AMQP_BASIC_HEADERS_FLAG;
    properties.content_type = amqp_cstring_bytes("application/json");
    properties.delivery_mode = 2;
    properties.headers.num_entries = 1;
    properties.headers.entries = headers;
    if (!reject_reason.empty()) {
        headers[1].key = amqp_cstring_bytes("x-original-routing-key");
        headers[1].value.kind = AMQP_FIELD_KIND_UTF8;
        headers[1].value.value.bytes = amqp_cstring_bytes(
            original_routing_key.empty() ? kRoutingKey : original_routing_key.c_str());
        headers[2].key = amqp_cstring_bytes("x-reject-reason");
        headers[2].value.kind = AMQP_FIELD_KIND_UTF8;
        headers[2].value.value.bytes = amqp_cstring_bytes(reject_reason.c_str());
        properties.headers.num_entries = 3;
    }
    if (!message_id.empty()) {
        properties._flags |= AMQP_BASIC_MESSAGE_ID_FLAG;
        properties.message_id = amqp_cstring_bytes(message_id.c_str());
    }

    const int publish_status = amqp_basic_publish(
        connection,
        channel_,
        amqp_cstring_bytes(kExchange),
        amqp_cstring_bytes(routing_key.c_str()),
        1,
        0,
        &properties,
        amqp_bytes_t{body.size(), const_cast<char*>(body.data())});
    if (publish_status != AMQP_STATUS_OK) {
        throw std::runtime_error("Publication de transfert RabbitMQ impossible : "
            + std::string(amqp_error_string2(publish_status)));
    }

    while (true) {
        amqp_frame_t frame{};
        const int frame_status = amqp_simple_wait_frame(connection, &frame);
        if (frame_status != AMQP_STATUS_OK) {
            throw std::runtime_error("Confirmation de transfert non reçue : "
                + std::string(amqp_error_string2(frame_status)));
        }
        if (frame.frame_type != AMQP_FRAME_METHOD) {
            continue;
        }
        if (frame.payload.method.id == AMQP_BASIC_ACK_METHOD) {
            break;
        }
        if (frame.payload.method.id == AMQP_BASIC_NACK_METHOD) {
            throw std::runtime_error("RabbitMQ a refusé le transfert du message");
        }
        if (frame.payload.method.id == AMQP_BASIC_RETURN_METHOD) {
            throw std::runtime_error("RabbitMQ n'a routé le transfert vers aucune file");
        }
    }
}

void RabbitMqWorker::reject_message(
    const std::string& body,
    const std::string& reason,
    const std::string& message_id,
    unsigned int attempt,
    const std::string& original_routing_key) {
    publish_confirmed(
        kRejectRoutingKey, body, message_id, attempt, reason, original_routing_key);
    std::cout << "Message rejeté après la tentative " << attempt
              << " (" << reason << ")" << std::endl;
}

void RabbitMqWorker::retry_message(
    const std::string& body,
    const std::string& message_id,
    unsigned int current_attempt,
    const std::string& original_routing_key) {
    const auto schedule = retry_after_failure(current_attempt, original_routing_key);
    if (!schedule) {
        throw std::logic_error("Aucun retry disponible pour cette tentative");
    }
    const std::string routing_key(schedule->queue);
    publish_confirmed(routing_key, body, message_id, schedule->next_attempt);
    std::cout << "Échec de la tentative " << current_attempt
              << " ; retry " << schedule->next_attempt << " programmé dans "
              << schedule->delay_ms << " ms" << std::endl;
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
        amqp_basic_qos(connection, channel_, 0, 1, 0),
        "Configuration du préchargement");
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
    check_reply(
        amqp_basic_consume(
            connection,
            channel_,
            amqp_cstring_bytes(kCancelQueue),
            amqp_empty_bytes,
            0,
            0,
            0,
            amqp_empty_table),
        "Démarrage du consommateur CoursAnnule");

    while (true) {
        amqp_envelope_t envelope{};
        const amqp_rpc_reply_t reply = amqp_consume_message(connection, &envelope, nullptr, 0);
        if (reply.reply_type != AMQP_RESPONSE_NORMAL) {
            throw std::runtime_error("Réception RabbitMQ interrompue (réponse AMQP "
                + std::to_string(reply.reply_type) + ")");
        }

        try {
            const std::string body = amqp_bytes_to_string(envelope.message.body);
            const std::string message_id =
                envelope.message.properties._flags & AMQP_BASIC_MESSAGE_ID_FLAG
                ? amqp_bytes_to_string(envelope.message.properties.message_id)
                : std::string{};
            const std::string routing_key = amqp_bytes_to_string(envelope.routing_key);
            unsigned int attempt = 1;
            try {
                attempt = attempt_from_properties(envelope.message.properties);
            } catch (const std::exception& exception) {
                reject_message(
                    body,
                    std::string("En-tête de tentative invalide : ") + exception.what(),
                    message_id,
                    attempt,
                    routing_key);
                acknowledge_message(envelope.delivery_tag);
                amqp_destroy_envelope(&envelope);
                continue;
            }

            nlohmann::json event;
            try {
                event = nlohmann::json::parse(body);
            } catch (const nlohmann::json::exception& exception) {
                reject_message(
                    body,
                    std::string("JSON invalide : ") + exception.what(),
                    message_id,
                    attempt,
                    routing_key);
                acknowledge_message(envelope.delivery_tag);
                amqp_destroy_envelope(&envelope);
                continue;
            }

            std::string reason;
            bool event_valide = false;
            if (routing_key == kRoutingKey) {
                event_valide = validate_place_liberee_event(event, reason);
            } else if (routing_key == kCancelRoutingKey) {
                event_valide = validate_cours_annule_event(event, reason);
            } else {
                reason = "clé de routage non prise en charge : " + routing_key;
            }
            if (!event_valide) {
                reject_message(body, reason, message_id, attempt, routing_key);
                acknowledge_message(envelope.delivery_tag);
                amqp_destroy_envelope(&envelope);
                continue;
            }

            bool traitement_echoue = false;
            std::string raison_echec;
            try {
                if (routing_key == kRoutingKey) {
                    traitement_place_liberee_.executer(event);
                } else {
                    traitement_cours_annule_.executer(event);
                }
            } catch (const std::exception& exception) {
                traitement_echoue = true;
                raison_echec = exception.what();
            } catch (...) {
                traitement_echoue = true;
                raison_echec = "exception inconnue pendant le traitement";
            }

            if (traitement_echoue) {
                std::cerr << "Échec de traitement : eventId=" << message_id
                          << " tentative=" << attempt
                          << " raison=" << raison_echec << std::endl;
                if (retry_after_failure(attempt, routing_key)) {
                    retry_message(body, message_id, attempt, routing_key);
                } else {
                    reject_message(body, raison_echec, message_id, attempt, routing_key);
                }
            }

            acknowledge_message(envelope.delivery_tag);
        } catch (...) {
            amqp_destroy_envelope(&envelope);
            throw;
        }
        amqp_destroy_envelope(&envelope);
    }
}

} 
