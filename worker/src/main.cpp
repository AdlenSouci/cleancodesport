#include "rabbitmq_worker.hpp"
#include "postgres_promotion.hpp"

#include <cstdlib>
#include <exception>
#include <iostream>
#include <string>

namespace {

std::string environment_or(const char* name, const char* fallback) {
    const char* value = std::getenv(name);
    return value == nullptr || *value == '\0' ? fallback : value;
}

int port_or_default() {
    const std::string value = environment_or("AMQP_PORT", "5672");
    try {
        const int port = std::stoi(value);
        if (port < 1 || port > 65535) {
            throw std::out_of_range("port");
        }
        return port;
    } catch (const std::exception&) {
        throw std::runtime_error("AMQP_PORT doit être un port compris entre 1 et 65535");
    }
}

}

int main() {
    try {
        cleancodesport::PromotionListeAttentePostgres promotion(
            environment_or("DATABASE_URL", "postgres://app:app@postgres:5432/sport"));
        cleancodesport::TraiterPlaceLiberee traitement(promotion);
        cleancodesport::RabbitMqWorker worker(
            environment_or("AMQP_HOST", "rabbitmq"),
            port_or_default(),
            environment_or("AMQP_USER", "guest"),
            environment_or("AMQP_PASSWORD", "guest"),
            environment_or("AMQP_VHOST", "/"),
            traitement);
        worker.run();
    } catch (const std::exception& exception) {
        std::cerr << "Erreur worker : " << exception.what() << std::endl;
        return 1;
    }
    return 0;
}
