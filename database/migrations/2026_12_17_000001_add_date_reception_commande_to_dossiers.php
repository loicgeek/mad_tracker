<?php

use App\Models\Dossier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demande client du 17/12/2026 :
 *  - distinguer les affaires par année → nouvelle « Date réception commande ».
 *    La date de création ne convient pas : tout l'historique a été importé le
 *    03/08/2026. Rétro-remplissage depuis la date contenue dans la référence
 *    (« AN 250220-001FI » → 20/02/2025), à défaut la date de création.
 *  - créer le dossier dès la réception de commande → le statut « en_attente »
 *    (libellé « Commande reçue ») couvre la période avant la MAD réelle.
 *    Les dossiers « MAD Fournisseur » sans date MAD réelle y basculent.
 *
 * Écritures en SQL direct : pas de mail « changement de statut » envoyé pour
 * ce reclassement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->date('date_reception_commande')->nullable()->after('date_promise_client')->index();
        });

        DB::table('dossiers')->select('id', 'reference_affaire', 'created_at')->orderBy('id')
            ->chunk(200, function ($rows) {
                foreach ($rows as $row) {
                    $date = Dossier::dateDepuisReference($row->reference_affaire)
                        ?? substr((string) $row->created_at, 0, 10);
                    DB::table('dossiers')->where('id', $row->id)->update(['date_reception_commande' => $date]);
                }
            });

        DB::table('dossiers')
            ->where('statut', 'mad_fournisseur')
            ->whereNotExists(fn ($q) => $q->from('etape_mad_fournisseurs')
                ->whereColumn('etape_mad_fournisseurs.dossier_id', 'dossiers.id')
                ->whereNotNull('date_mad_reelle'))
            ->update(['statut' => 'en_attente']);
    }

    public function down(): void
    {
        DB::table('dossiers')->where('statut', 'en_attente')->update(['statut' => 'mad_fournisseur']);

        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropIndex(['date_reception_commande']);
            $table->dropColumn('date_reception_commande');
        });
    }
};
