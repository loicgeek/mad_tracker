<?php

namespace App\Http\Livewire;

use Livewire\Component;
use App\Models\Dossier;
use App\Models\Client;
use App\Models\Fournisseur;
use Illuminate\Support\Facades\DB;

class Dashboard extends Component
{
    public array $stats = [];
    public array $alertes = [];
    public array $chartStatuts = [];
    public array $chartMensuel = [];
    public array $chartCouts = [];

    public function mount(): void
    {
        $this->loadStats();
        $this->loadAlertes();
        $this->loadCharts();
    }

    private function loadStats(): void
    {
        $livresBase = DB::table('etape_livraisons')
            ->whereNotNull('date_livraison_reelle')
            ->whereNotNull('date_livraison_prevue');

        $totalLivres = (clone $livresBase)->count();

        $this->stats = [
            'total'        => Dossier::count(),
            'en_cours'     => Dossier::enCours()->count(),
            'finalises'    => Dossier::finalises()->count(),
            'avec_alertes' => Dossier::withAlertes()->count(),
            'clients'      => Client::count(),
            'fournisseurs' => Fournisseur::count(),
            'moy_traitement' => round(
                DB::table('etape_transitaires')
                    ->whereNotNull('temps_traitement_jours')
                    ->avg('temps_traitement_jours') ?? 0, 1
            ),
            'pod_en_attente' => Dossier::where('alerte_pod_manquante', true)->count(),
            'total_livres'   => $totalLivres,
            'nb_traitement'  => DB::table('etape_transitaires')->whereNotNull('temps_traitement_jours')->count(),
            // Nouveaux KPIs
            'taux_livraison_temps' => $totalLivres > 0
                ? round((clone $livresBase)->where('ecart_livraison_jours', '<=', 0)->count() / $totalLivres * 100, 1)
                : 0,
            'taux_retard' => $totalLivres > 0
                ? round((clone $livresBase)->where('ecart_livraison_jours', '>', 0)->count() / $totalLivres * 100, 1)
                : 0,
            'delai_moyen_livraison' => round(
                (clone $livresBase)->avg('ecart_livraison_jours') ?? 0, 1
            ),
            'ecart_cout_total' => round(
                DB::table('dossiers')
                    ->whereNotNull('cout_reel')
                    ->whereNotNull('cout_transitaire')
                    ->whereNull('deleted_at')
                    ->selectRaw('SUM(cout_reel - cout_transitaire) as ecart')
                    ->value('ecart') ?? 0, 2
            ),
            'ecart_cout_pct' => round(
                DB::table('dossiers')
                    ->whereNotNull('cout_reel')
                    ->whereNotNull('cout_transitaire')
                    ->where('cout_transitaire', '>', 0)
                    ->whereNull('deleted_at')
                    ->selectRaw('AVG((cout_reel - cout_transitaire) / cout_transitaire * 100) as pct')
                    ->value('pct') ?? 0, 1
            ),
        ];
    }

    private function loadAlertes(): void
    {
        $this->alertes = Dossier::withAlertes()
            ->with(['client'])
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn($d) => [
                'id'        => $d->id,
                'reference' => $d->reference_affaire,
                'client'    => $d->client->nom ?? '-',
                'statut'    => $d->statut_label,
                'color'     => $d->statut_color,
                'url'       => $d->url_alerte,
                'alertes'   => array_values(array_map(
                    fn ($a) => ['label' => $a['label'], 'url' => route('dossiers.show', $d->id) . '#etape-' . $a['etape']],
                    $d->alertes_actives
                )),
            ])
            ->toArray();
    }

    private function loadCharts(): void
    {
        // Répartition par statut
        $statutData = Dossier::select('statut', DB::raw('count(*) as total'))
            ->groupBy('statut')
            ->pluck('total', 'statut')
            ->toArray();

        $labels = ['en_attente','mad_fournisseur','facture','transitaire_ok','enleve','livre','finalise'];
        $labelsNice = ['Commande reçue','MAD Fourn.','Facturé','Transitaire OK','Enlevé','Livré','Finalisé'];
        $this->chartStatuts = [
            'labels' => $labelsNice,
            'data'   => array_map(fn($s) => $statutData[$s] ?? 0, $labels),
        ];

        // Coût prévu vs réel par mois
        $coutsMensuels = DB::table('dossiers')
            ->whereNotNull('cout_reel')
            ->whereNotNull('cout_transitaire')
            ->whereNull('deleted_at')
            ->where('date_reception_commande', '>=', now()->subYear()->startOfMonth()->toDateString())
            ->select(
                DB::raw('YEAR(date_reception_commande) as year'),
                DB::raw('MONTH(date_reception_commande) as month'),
                DB::raw('AVG(cout_transitaire) as moy_prevu'),
                DB::raw('AVG(cout_reel) as moy_reel'),
            )
            ->groupBy('year', 'month')
            ->orderBy('year')->orderBy('month')
            ->get();

        $this->chartCouts = [
            'labels' => $coutsMensuels->map(fn($r) => sprintf('%02d/%d', $r->month, $r->year))->toArray(),
            'prevu'  => $coutsMensuels->map(fn($r) => round($r->moy_prevu, 2))->toArray(),
            'reel'   => $coutsMensuels->map(fn($r) => round($r->moy_reel, 2))->toArray(),
        ];

        // Dossiers par mois (12 derniers mois)
        $monthly = Dossier::select(
                DB::raw('YEAR(date_reception_commande) as year'),
                DB::raw('MONTH(date_reception_commande) as month'),
                DB::raw('count(*) as total')
            )
            ->where('date_reception_commande', '>=', now()->subYear()->startOfMonth()->toDateString())
            ->groupBy('year', 'month')
            ->orderBy('year')->orderBy('month')
            ->get();

        $this->chartMensuel = [
            'labels' => $monthly->map(fn($r) => sprintf('%02d/%d', $r->month, $r->year))->toArray(),
            'data'   => $monthly->pluck('total')->toArray(),
        ];
    }

    public function render()
    {
        return view('livewire.dashboard')->layout('layouts.app', ['title' => 'Tableau de bord']);
    }
}
