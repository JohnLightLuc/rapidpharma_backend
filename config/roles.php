<?php

// w = modification, r = lecture. Module absent = aucun accès.
return [
    'super' => ['label' => 'Super-administrateur', 'description' => 'Tous les modules, gestion des administrateurs', 'access' => '*'],
    'support' => ['label' => 'Support patients', 'description' => 'Clients, recherches, tickets et recrédits', 'access' => [
        'dash' => 'r', 'clients' => 'w', 'searches' => 'w', 'subs' => 'r', 'sante' => 'r', 'tickets' => 'w', 'content' => 'r']],
    'ref' => ['label' => 'Référentiels & KYC', 'description' => 'Inscriptions, pharmacies, box, garde, organismes', 'access' => [
        'dash' => 'r', 'kyc' => 'w', 'pharmas' => 'w', 'boxes' => 'w', 'garde' => 'w', 'orgs' => 'w', 'searches' => 'r']],
    'fin' => ['label' => 'Finances', 'description' => 'Trésorerie, paiements et tarification', 'access' => [
        'dash' => 'r', 'treso' => 'w', 'pays' => 'w', 'tarifs' => 'w', 'subs' => 'r']],
    'lecture' => ['label' => 'Pharmacien référent · lecture', 'description' => 'Consultation seule, hors finances et configuration', 'access' => [
        'dash' => 'r', 'kyc' => 'r', 'pharmas' => 'r', 'boxes' => 'r', 'garde' => 'r', 'orgs' => 'r', 'clients' => 'r',
        'searches' => 'r', 'subs' => 'r', 'sante' => 'r', 'tickets' => 'r', 'content' => 'r']],
    'tech' => ['label' => 'Prestataire · technique', 'description' => 'Paramètres de recherche et journal', 'access' => [
        'dash' => 'r', 'params' => 'w', 'admins' => 'r']],
];
