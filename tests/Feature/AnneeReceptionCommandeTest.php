<?php

namespace Tests\Feature;

use App\Http\Livewire\Analyse;
use App\Http\Livewire\DossierForm;
use App\Http\Livewire\DossierIndex;
use App\Models\Client;
use App\Models\Dossier;
use App\Models\User;
use App\Notifications\DossierStatutChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Demande client du 17/12/2026 : filtre par année (date de réception de
 * commande) et création du dossier dès la réception de la commande.
 *
 * Nécessite MySQL (YEAR(), enums) :
 *   DB_CONNECTION=mysql DB_DATABASE=… php artisan test
 */
class AnneeReceptionCommandeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'nom' => 'Test', 'prenom' => 'Admin', 'initiales' => 'TA',
            'email' => 'admin@example.test', 'password' => bcrypt('secret'),
            'role' => 'super_admin', 'actif' => true,
        ]);
        $this->client = Client::create(['nom' => 'Client Test']);
    }

    private function dossier(string $reference, array $attrs = []): Dossier
    {
        return Dossier::create(array_merge([
            'reference'         => Dossier::genererReference(),
            'reference_affaire' => $reference,
            'user_id'           => $this->user->id,
            'client_id'         => $this->client->id,
            'incoterm'          => 'FCA_USINE',
        ], $attrs));
    }

    public function test_la_date_est_lue_dans_la_reference(): void
    {
        $this->assertSame('2025-02-20', Dossier::dateDepuisReference('AN 250220-001FI C3'));
        $this->assertSame('2026-05-08', Dossier::dateDepuisReference(' CG 260508-001DB-PJ-C3'));
        $this->assertSame('2025-10-30', Dossier::dateDepuisReference('EPS CH 251030-001LN P1'));
        $this->assertSame('2019-09-23', Dossier::dateDepuisReference('190923-003AG'));
        $this->assertNull(Dossier::dateDepuisReference('DOSSIER SANS DATE'));
        $this->assertNull(Dossier::dateDepuisReference('AN 251399-001FI'), 'mois 13 invalide');
        $this->assertNull(Dossier::dateDepuisReference(null));
    }

    public function test_la_date_de_reception_est_remplie_a_la_creation(): void
    {
        $this->assertSame('2025-02-20', $this->dossier('AN 250220-001FI')->date_reception_commande->toDateString());

        $saisie = $this->dossier('AN 250220-002FI', ['date_reception_commande' => '2025-03-01']);
        $this->assertSame('2025-03-01', $saisie->date_reception_commande->toDateString(), 'la saisie prime sur la référence');

        $this->assertSame(today()->toDateString(), $this->dossier('SANS DATE')->date_reception_commande->toDateString());
    }

    public function test_statut_commande_recue_jusqu_a_la_mad_reelle(): void
    {
        Notification::fake();

        $d = $this->dossier('GA 261201-001LN');
        $d->etapeMadFournisseur()->create(['date_mad_fournisseur' => '2027-01-15']);
        $d->load('etapeMadFournisseur')->recalculerStatut();

        $this->assertSame('en_attente', $d->statut);
        $this->assertSame('Commande reçue', $d->statut_label);
        Notification::assertNothingSent();

        $d->etapeMadFournisseur->update(['date_mad_reelle' => '2027-01-20']);
        $d->load('etapeMadFournisseur')->recalculerStatut();

        $this->assertSame('mad_fournisseur', $d->statut);
        Notification::assertSentTo($this->user, DossierStatutChanged::class);
    }

    public function test_scope_annee_et_liste_des_annees(): void
    {
        $this->dossier('AN 240110-001TL');
        $this->dossier('AN 250220-001FI');
        $this->dossier('GA 260520-001LN');
        $this->dossier('GA 260611-002LN');

        $this->assertSame([2026, 2025, 2024], Dossier::annees());
        $this->assertSame(2, Dossier::annee(2026)->count());
        $this->assertSame(1, Dossier::annee('2025')->count());
        $this->assertSame(4, Dossier::annee('')->count(), 'sans année : pas de filtre');
    }

    public function test_filtre_annee_de_la_liste_des_dossiers(): void
    {
        $this->dossier('AN 250220-001FI');
        $this->dossier('GA 260520-001LN');

        Livewire::actingAs($this->user)
            ->test(DossierIndex::class)
            ->assertSee('AN 250220-001FI')
            ->assertSee('GA 260520-001LN')
            ->set('filterAnnee', '2026')
            ->assertSee('GA 260520-001LN')
            ->assertDontSee('AN 250220-001FI');
    }

    public function test_creation_d_un_dossier_a_la_reception_de_commande(): void
    {
        Notification::fake();

        Livewire::actingAs($this->user)
            ->test(DossierForm::class)
            ->set('reference_affaire', 'CM 261216-001LN')
            ->assertSet('date_reception_commande', '2026-12-16')
            ->set('client_id', $this->client->id)
            ->set('user_id', $this->user->id)
            ->set('mad_date_fournisseur', '2027-02-10')
            ->call('save')
            ->assertHasNoErrors();

        $d = Dossier::where('reference_affaire', 'CM 261216-001LN')->firstOrFail();
        $this->assertSame('en_attente', $d->statut);
        $this->assertSame('2026-12-16', $d->date_reception_commande->toDateString());
        $this->assertSame('2027-02-10', $d->etapeMadFournisseur->date_mad_fournisseur->toDateString());
    }

    public function test_fiche_dossier_affiche_les_nouvelles_dates(): void
    {
        $d = $this->dossier('AN 250220-001FI');
        $d->etapeMadFournisseur()->create(['date_mad_fournisseur' => '2025-03-15']);

        $this->withoutVite()->actingAs($this->user)
            ->get(route('dossiers.show', $d->id))
            ->assertOk()
            ->assertSee('Commande reçue le 20/02/2025')
            ->assertSee('Sur AR fournisseur')
            ->assertSee('15/03/2025');
    }

    public function test_analyses_par_annee(): void
    {
        $this->dossier('AN 240110-001TL');
        $this->dossier('AN 250220-001FI');
        $this->dossier('AN 250321-001TL');

        Livewire::actingAs($this->user)
            ->test(Analyse::class)
            ->set('periode', '2025')
            ->assertSet('statsGlobales.total', 2)
            ->set('periode', '2024')
            ->assertSet('statsGlobales.total', 1);
    }

    public function test_exports_filtres_par_annee(): void
    {
        $this->dossier('AN 250220-001FI');
        $this->dossier('GA 260520-001LN');

        $this->actingAs($this->user)
            ->get(route('export.dossiers', ['annee' => 2026]))
            ->assertOk();

        $this->assertSame(1, (new \App\Exports\DossiersExport(['annee' => '2026']))->query()->count());
        $this->assertSame(2, (new \App\Exports\DossiersExport(['statut' => 'en_cours']))->query()->count());

        $csv = $this->actingAs($this->user)->get(route('export.analyses', ['periode' => '2025']));
        $csv->assertOk();
        $this->assertStringContainsString('année 2025', $csv->streamedContent());
    }
}
