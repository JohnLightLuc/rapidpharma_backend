<?php

namespace App\Notifications;

/**
 * Types de notifications : la valeur est le champ `type` de `GET notifications` et du push (`data.type`).
 *
 * Chaque cas indique qui la reçoit, l'écran que l'application ouvre au toucher et les clés ajoutées à `data`.
 * Liste complète et charge utile du push : docs/api-notifications.md. Un nouveau type s'ajoute ici et dans les
 * deux applications (enum NotificationType de rp_push) ; un type inconnu ouvre la liste des notifications.
 */
enum NotificationType: string
{
    // ─── Patient ────────────────────────────────────────────────────────────────

    /** Une pharmacie a remis un code de recherche au patient. Écran : saisie du code. Clés : code, expires_at. */
    case SearchCode = 'search.code';

    /** Une pharmacie a des produits demandés. Écran : la recherche. Clé : search (référence). */
    case SearchAnswered = 'search.answered';

    /** Fin du délai sans réponse ; recherche payée recréditée. Écran : la recherche. Clé : search. */
    case SearchNoAnswer = 'search.no_answer';

    /** Recherche recréditée par le support. Écran : porte-monnaie. Clé : search. */
    case SearchRecredited = 'search.recredited';

    /** La pharmacie garde les produits. Écran : la mise de côté. Clés : reservation, search, expires_at. */
    case ReservationConfirmed = 'reservation.confirmed';

    /** La pharmacie refuse la mise de côté. Écran : la mise de côté. Clés : reservation, search. */
    case ReservationRefused = 'reservation.refused';

    /** Produits retirés : invitation à donner un avis. Écran : la mise de côté. Clés : reservation, search. */
    case ReservationPicked = 'reservation.picked';

    /** Délai de retrait ou de confirmation dépassé. Écran : la mise de côté. Clés : reservation, search. */
    case ReservationExpired = 'reservation.expired';

    /** Crédit ajouté par RapidPharma. Écran : porte-monnaie. Clé : amount. */
    case WalletCredit = 'wallet.credit';

    /** Recharge mobile money réussie. Écran : porte-monnaie. Clés : payment, amount. */
    case WalletRecharged = 'wallet.recharged';

    /** Recharge mobile money échouée. Écran : porte-monnaie. Clé : payment. */
    case WalletRechargeFailed = 'wallet.recharge_failed';

    /** Heure d'une prise de médicament. Écran : Santé, médication. Clés : medication, scheduled_at. */
    case HealthIntake = 'health.intake';

    /** Rendez-vous à venir. Écran : Santé, rendez-vous. Clé : appointment. */
    case HealthAppointment = 'health.appointment';

    /** Produit de la boîte à pharmacie bientôt périmé. Écran : Santé, boîte. Clé : cabinet_item. */
    case HealthExpiry = 'health.expiry';

    /** Abonnement bientôt terminé. Écran : abonnement. Clé : subscription. */
    case SubscriptionEnding = 'subscription.ending';

    /** Export des données prêt à télécharger. Écran : Mes données. Clé : export. */
    case DataExportReady = 'data.export_ready';

    /** Export des données échoué. Écran : Mes données. Clé : export. */
    case DataExportFailed = 'data.export_failed';

    // ─── Pharmacie ──────────────────────────────────────────────────────────────

    /** Nouvelle requête d'un patient, aux membres qui ont le droit « reply ». Écran : la requête. Clés : request, search. */
    case RequestNew = 'request.new';

    /** Nouvelle mise de côté à confirmer, aux membres qui ont le droit « retrait ». Écran : la mise de côté. Clé : reservation. */
    case ReservationNew = 'reservation.new';

    /** Décision sur le dossier d'inscription, au titulaire. Écran : suivi du dossier. Clé : decision (approve, more, reject). */
    case PharmacyApplication = 'pharmacy.application';

    /** Pharmacie suspendue, retirée ou réactivée, au titulaire. Écran : accueil. Clé : status. */
    case PharmacyStatus = 'pharmacy.status';

    /** Gardes publiées, au titulaire. Écran : calendrier de garde. Clé : starts_at (liste). */
    case GardePlanned = 'garde.planned';

    /** Article publié par RapidPharma, aux membres qui ont le droit « art ». Écran : l'article. Clé : article. */
    case ArticlePublished = 'article.published';

    /** Article refusé ou retiré, aux membres qui ont le droit « art ». Écran : l'article. Clé : article. */
    case ArticleRemoved = 'article.removed';

    // ─── Patient et pharmacie ───────────────────────────────────────────────────

    /** Nouveau message : le patient reçoit la réponse d'un pharmacien, les membres « chat » le message d'un patient. Écran : la discussion. Clé : conversation. */
    case ConversationMessage = 'conversation.message';

    /** Réponse du support. Écran : notifications (pas d'écran de ticket). Clé : ticket (référence). */
    case TicketReply = 'ticket.reply';

    /** Recherche recréditée à la suite d'un ticket. Écran : notifications. Clé : ticket. */
    case TicketRecredit = 'ticket.recredit';

    /** Ticket clôturé. Écran : notifications. Clé : ticket. */
    case TicketClosed = 'ticket.closed';

    /**
     * Réglage du profil patient qui coupe le push de ce type (`PATCH me`). La notification reste dans l'application.
     * Les mises de côté, l'argent, les messages et le support passent toujours : le patient attend une suite.
     */
    public function preference(): ?string
    {
        return match ($this) {
            self::SearchCode, self::SearchAnswered, self::SearchNoAnswer => 'notify_searches',
            self::HealthIntake, self::HealthAppointment, self::HealthExpiry => 'notify_health',
            self::SubscriptionEnding => 'notify_subscription',
            default => null,
        };
    }

    /** Doit sonner tout de suite, même téléphone en veille : la pharmacie a peu de temps pour répondre. */
    public function isUrgent(): bool
    {
        return in_array($this, [self::RequestNew, self::ReservationNew], true);
    }
}
