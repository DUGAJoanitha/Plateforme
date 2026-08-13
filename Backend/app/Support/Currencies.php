<?php

namespace App\Support;

/**
 * Plan §B.7 — liste fermée de devises supportées (codes ISO 4217). Pas de
 * table dédiée : une simple liste suffit tant qu'aucune organisation n'a
 * besoin d'en ajouter dynamiquement — évite une table + un CRUD pour un
 * besoin non exprimé.
 */
class Currencies
{
    public const CODES = ['XOF', 'XAF', 'EUR', 'USD', 'GBP', 'CAD', 'CHF'];
}
