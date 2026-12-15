cmake_minimum_required(VERSION 3.20)
project(cleancodesport_worker LANGUAGES CXX)

set(CMAKE_CXX_STANDARD 20)
set(CMAKE_CXX_STANDARD_REQUIRED ON)
set(CMAKE_CXX_EXTENSIONS OFF)

find_package(nlohmann_json 3.2.0 REQUIRED)
find_package(PostgreSQL REQUIRED)
find_library(RABBITMQ_LIBRARY rabbitmq REQUIRED)

add_library(event_contract src/event_contract.cpp)
target_include_directories(event_contract PUBLIC include)
target_link_libraries(event_contract PUBLIC nlohmann_json::nlohmann_json)

add_executable(worker src/main.cpp src/rabbitmq_worker.cpp)
target_sources(worker PRIVATE
    src/place_liberee_handler.cpp
    src/cours_annule_handler.cpp
    src/postgres_promotion.cpp
    src/promotion_avec_pannes.cpp)
target_include_directories(worker PRIVATE include)
target_link_libraries(worker PRIVATE event_contract PostgreSQL::PostgreSQL ${RABBITMQ_LIBRARY})

enable_testing()
add_executable(event_contract_test tests/event_contract_test.cpp)
target_link_libraries(event_contract_test PRIVATE event_contract)
add_test(NAME event_contract_test COMMAND event_contract_test)
add_executable(place_liberee_handler_test
    tests/place_liberee_handler_test.cpp
    src/place_liberee_handler.cpp)
target_include_directories(place_liberee_handler_test PRIVATE include)
target_link_libraries(place_liberee_handler_test PRIVATE nlohmann_json::nlohmann_json)
add_test(NAME place_liberee_handler_test COMMAND place_liberee_handler_test)
add_executable(cours_annule_handler_test
    tests/cours_annule_handler_test.cpp
    src/cours_annule_handler.cpp)
target_include_directories(cours_annule_handler_test PRIVATE include)
target_link_libraries(cours_annule_handler_test PRIVATE nlohmann_json::nlohmann_json)
add_test(NAME cours_annule_handler_test COMMAND cours_annule_handler_test)
add_executable(retry_policy_test tests/retry_policy_test.cpp)
target_include_directories(retry_policy_test PRIVATE include)
add_test(NAME retry_policy_test COMMAND retry_policy_test)
add_executable(promotion_avec_pannes_test
    tests/promotion_avec_pannes_test.cpp
    src/promotion_avec_pannes.cpp)
target_include_directories(promotion_avec_pannes_test PRIVATE include)
target_link_libraries(promotion_avec_pannes_test PRIVATE nlohmann_json::nlohmann_json)
add_test(NAME promotion_avec_pannes_test COMMAND promotion_avec_pannes_test)
