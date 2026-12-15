#pragma once

#include "panne_aleatoire.hpp"

#include <nlohmann/json.hpp>

#include <string>
#include <vector>

namespace cleancodesport {

class RegistreEvenementsTraites {
public:
    virtual ~RegistreEvenementsTraites() = default;
    virtual bool dejaTraite(const std::string& event_id) = 0;
    virtual void marquerTraite(const std::string& event_id) = 0;
};

class NotifierParticipantsCoursAnnule {
public:
    virtual ~NotifierParticipantsCoursAnnule() = default;
    virtual void notifier(
        const std::string& event_id,
        const std::string& cours_id,
        const std::string& cours_intitule,
        const std::vector<std::string>& participants_ids) = 0;
};

class TraiterCoursAnnule {
public:
    TraiterCoursAnnule(
        RegistreEvenementsTraites& registre,
        NotifierParticipantsCoursAnnule& notifications);
    bool executer(const nlohmann::json& event);

private:
    RegistreEvenementsTraites& registre_;
    NotifierParticipantsCoursAnnule& notifications_;
};

class NotificationCoursAnnuleJournal final : public NotifierParticipantsCoursAnnule {
public:
    void notifier(
        const std::string& event_id,
        const std::string& cours_id,
        const std::string& cours_intitule,
        const std::vector<std::string>& participants_ids) override;
};

class NotificationCoursAnnuleAvecPannes final : public NotifierParticipantsCoursAnnule {
public:
    NotificationCoursAnnuleAvecPannes(
        NotifierParticipantsCoursAnnule& delegate,
        double taux_echec);

    void notifier(
        const std::string& event_id,
        const std::string& cours_id,
        const std::string& cours_intitule,
        const std::vector<std::string>& participants_ids) override;

private:
    NotifierParticipantsCoursAnnule& delegate_;
    PanneAleatoire panne_;
};

}
