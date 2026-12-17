<?php

namespace App\Support;

/**
 * Période des analyses : « 12 » = les 12 derniers mois, « 2026 » = l'année 2026.
 * Toujours basée sur la date de réception de commande, pas sur la date de
 * création (l'historique a été importé en bloc le 03/08/2026).
 */
final class Periode
{
    public static function estAnnee(string $periode): bool
    {
        return (bool) preg_match('/^\d{4}$/', $periode);
    }

    /** @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $query */
    public static function appliquer($query, string $periode)
    {
        $col = 'dossiers.date_reception_commande';

        if (self::estAnnee($periode)) {
            return $query->whereYear($col, (int) $periode);
        }

        return $query->where($col, '>=', now()->subMonths(max(1, (int) $periode ?: 12))->toDateString());
    }

    public static function libelle(string $periode): string
    {
        return self::estAnnee($periode) ? "année {$periode}" : ((int) $periode ?: 12) . ' derniers mois';
    }
}
