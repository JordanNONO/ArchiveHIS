<?php

namespace App\Services;

use App\Models\FluctuationRh;
use App\Models\TelephonieDetention;
use App\Models\TelephonieLigne;
use Illuminate\Support\Collection;

/**
 * Ce qui demande une action sur le parc — la partie de la vue d'ensemble qui
 * sert vraiment à quelque chose.
 *
 * Trois alertes, et chacune répond à un oubli qu'un suivi de tête ne rattrape
 * jamais :
 *
 *  - du matériel qui n'est pas revenu après un départ ;
 *  - une ligne active que plus personne ne détient, donc un forfait payé pour
 *    rien (c'est l'alerte qui se rentabilise toute seule : 19,90 € par mois
 *    oubliés pendant un an font 239 €) ;
 *  - un engagement qui arrive à échéance, seul moment où renégocier ou
 *    résilier coûte zéro.
 */
class TelephonieAlertes
{
    /** Au-delà, l'échéance est trop lointaine pour être actionnable. */
    private const JOURS_AVANT_ECHEANCE = 60;

    /** Lettres accentuées → lettre de base, sans dépendre de la plateforme (voir cleNom). */
    private const ACCENTS = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'Ç' => 'C', 'ç' => 'c',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ñ' => 'N', 'ñ' => 'n',
        'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ý' => 'Y', 'ý' => 'y', 'ÿ' => 'y',
        'Œ' => 'OE', 'œ' => 'oe', 'Æ' => 'AE', 'æ' => 'ae', 'ß' => 'ss',
    ];

    /**
     * Nom comparable : sans accents, en majuscules, espaces réduits.
     *
     * Indispensable parce que la sortie d'un salarié n'est écrite nulle part
     * dans `personnels` — elle vit dans la Fluctuation RH, section `sortie`,
     * avec un nom saisi à la main. Le rapprochement se fait donc sur le texte,
     * faute de clé étrangère. Même normalisation que la migration de reprise
     * des incidents, pour que les deux tombent d'accord.
     *
     * Les accents sont retirés SANS iconv(//TRANSLIT) : son résultat dépend de
     * la plateforme et de la locale (libiconv écrit « É » → « 'E », glibc en
     * locale « C » écrit « ? »). Le nettoyage qui suit transformait ce signe
     * en espace et coupait « Bélinga » en deux mots, si bien que « Élodie
     * Bélinga » et « BELINGA Elodie » n'étaient pas reconnues comme la même
     * personne — noms en double dans « Salariés sans téléphone » (retour
     * utilisateur 2026-12-01). Ici le résultat est identique partout.
     */
    public static function cleNom(?string $nom): string
    {
        $texte = preg_replace('/[^A-Za-z ]/', ' ', self::sansAccents($nom));

        return trim(preg_replace('/\s+/', ' ', strtoupper($texte)));
    }

    /**
     * Le texte sans accents, casse, chiffres et ponctuation inchangés — même
     * résultat sur toutes les plateformes (voir cleNom). Sert aussi aux
     * recherches qui doivent garder les chiffres (un numéro de téléphone).
     */
    public static function sansAccents(?string $texte): string
    {
        $texte = strtr((string) $texte, self::ACCENTS);
        // Lettre + accent séparé (saisie décomposée) ou lettre rare : intl
        // décompose, puis on retire les signes combinants.
        if (class_exists(\Normalizer::class)) {
            $texte = \Normalizer::normalize($texte, \Normalizer::FORM_D) ?: $texte;
        }

        return preg_replace('/\p{Mn}+/u', '', $texte) ?? $texte;
    }

    public function toutes(): array
    {
        $sorties = $this->materielApresSortie();

        return [
            'materiel_non_restitue' => $sorties->filter(fn (TelephonieDetention $d) => $d->alerte_ignoree_le === null)->values()->all(),
            // Masquées par « Ce n'est pas lui » : gardées visibles à part, pour
            // pouvoir les rétablir (un masque que personne ne retrouve est une
            // alerte perdue pour de bon).
            'materiel_ignore' => $sorties->filter(fn (TelephonieDetention $d) => $d->alerte_ignoree_le !== null)->values()->all(),
            'lignes_facturees_inutilement' => $this->lignesFactureesInutilement()->values()->all(),
            'engagements_proches' => $this->engagementsProches()->values()->all(),
        ];
    }

    public function nombre(): int
    {
        $toutes = $this->toutes();

        return count($toutes['materiel_non_restitue'])
            + count($toutes['lignes_facturees_inutilement'])
            + count($toutes['engagements_proches']);
    }

    /** Alertes affichées : sans celles que quelqu'un a masquées. */
    public function materielNonRestitue(): Collection
    {
        return $this->materielApresSortie()->filter(fn (TelephonieDetention $d) => $d->alerte_ignoree_le === null)->values();
    }

    /**
     * Du matériel encore détenu par quelqu'un dont la Fluctuation RH a
     * enregistré la sortie. Le départ déclenche la restitution, pas l'inverse :
     * c'est donc la section `sortie` qui fait foi, et non un état du parc que
     * personne n'aura pensé à mettre à jour.
     *
     * Chaque détention porte `sorti_le`, et aussi la ligne de sortie qui a
     * déclenché l'alerte (`sortie_ligne_id`, `sortie_mois`) : l'écran emmène
     * directement dessus pour vérifier si c'est bien la bonne personne.
     */
    private function materielApresSortie(): Collection
    {
        $sorties = [];
        $lignesSortie = FluctuationRh::where('section', 'sortie')
            ->whereNotNull('date_fin')
            ->whereDate('date_fin', '<=', now())
            ->get(['id', 'mois', 'salarie', 'date_fin']);

        foreach ($lignesSortie as $sortie) {
            $cle = self::cleNom($sortie->salarie);
            if ($cle === '') {
                continue;
            }
            // La sortie la plus récente l'emporte : un salarié peut être parti,
            // être revenu, et repartir.
            if (!isset($sorties[$cle]) || $sortie->date_fin > $sorties[$cle]['date']) {
                $sorties[$cle] = [
                    'date' => $sortie->date_fin,
                    'ligne_id' => $sortie->id,
                    'mois' => $sortie->mois->format('Y-m'),
                ];
            }
        }

        if (empty($sorties)) {
            return collect();
        }

        return TelephonieDetention::enCours()
            ->with(['personnel:id,nom,prenom', 'appareil:id,modele,imei', 'ligne:id,numero,operateur', 'remise'])
            ->get()
            ->map(function (TelephonieDetention $detention) use ($sorties) {
                $nom = $detention->nomSalarie();
                // Les deux ordres : la saisie libre écrit tantôt "MARTIN Sophie",
                // tantôt "Sophie MARTIN".
                $cles = [self::cleNom($nom)];
                if ($detention->personnel) {
                    $cles[] = self::cleNom("{$detention->personnel->prenom} {$detention->personnel->nom}");
                }

                foreach ($cles as $cle) {
                    if ($cle !== '' && isset($sorties[$cle])) {
                        $detention->setAttribute('sorti_le', $sorties[$cle]['date']);
                        $detention->setAttribute('sortie_ligne_id', $sorties[$cle]['ligne_id']);
                        $detention->setAttribute('sortie_mois', $sorties[$cle]['mois']);

                        return $detention;
                    }
                }

                return null;
            })
            ->filter()
            ->values();
    }

    /**
     * Lignes actives que personne ne détient et qui coûtent quelque chose.
     * `detentions` sert à dater l'oubli : depuis quand ce forfait tourne-t-il
     * dans le vide.
     */
    public function lignesFactureesInutilement(): Collection
    {
        return TelephonieLigne::facturationInutile()
            ->with(['detentions' => fn ($q) => $q->orderByDesc('date_fin')->limit(1)])
            ->get()
            ->map(function (TelephonieLigne $ligne) {
                $derniere = $ligne->detentions->first();
                $ligne->setAttribute('libre_depuis', $derniere?->date_fin);
                $ligne->setAttribute('perdu_depuis_libre', $this->perduDepuis($derniere?->date_fin, $ligne->cout_mensuel));

                return $ligne;
            });
    }

    /** Ce que l'oubli a déjà coûté, en euros — plus parlant qu'une date. */
    private function perduDepuis($depuis, $coutMensuel): ?float
    {
        if (!$depuis || !$coutMensuel) {
            return null;
        }

        $mois = max(0, $depuis->diffInMonths(now()));

        return round($mois * (float) $coutMensuel, 2);
    }

    /**
     * Engagements qui se terminent bientôt. Regroupés par date d'échéance :
     * quatre lignes qui tombent le même jour sont une seule négociation à
     * mener, pas quatre alertes à lire.
     */
    public function engagementsProches(): Collection
    {
        return TelephonieLigne::where('statut', 'active')
            ->whereNotNull('engagement_jusquau')
            ->whereDate('engagement_jusquau', '>=', now())
            ->whereDate('engagement_jusquau', '<=', now()->addDays(self::JOURS_AVANT_ECHEANCE))
            ->orderBy('engagement_jusquau')
            ->get(['id', 'numero', 'operateur', 'forfait', 'cout_mensuel', 'engagement_jusquau'])
            ->groupBy(fn (TelephonieLigne $l) => $l->engagement_jusquau->format('Y-m-d'))
            ->map(fn (Collection $lignes, string $date) => [
                'echeance' => $date,
                'jours_restants' => now()->startOfDay()->diffInDays($date, false),
                'operateur' => $lignes->first()->operateur,
                'nombre' => $lignes->count(),
                'cout_mensuel_total' => round($lignes->sum(fn ($l) => (float) $l->cout_mensuel), 2),
                'lignes' => $lignes->values(),
            ])
            ->values();
    }
}
