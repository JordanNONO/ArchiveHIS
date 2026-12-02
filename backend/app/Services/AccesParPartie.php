<?php

namespace App\Services;

use App\Models\AccesModule;
use App\Models\Utilisateurs;
use Illuminate\Validation\ValidationException;

/**
 * Accès par partie : un compte à « accès limité » n'ouvre que les parties de
 * l'application qui lui sont accordées — voir config/acces_modules.php pour le
 * catalogue et la migration ajoute_acces_par_partie_aux_utilisateurs pour le
 * pourquoi. Un seul endroit pour les règles : le middleware, les permissions
 * effectives, l'écran de création et /auth/me s'y réfèrent tous.
 *
 * Un compte SANS accès limité (le cas de tous les comptes existants) n'est
 * jamais touché : chaque méthode répond « rien à restreindre ». Les
 * administrateurs sont toujours exclus de la limitation.
 */
class AccesParPartie
{
    private const METHODES_LECTURE = ['GET', 'HEAD', 'OPTIONS'];

    public function catalogue(): array
    {
        return config('acces_modules.modules');
    }

    /** Ce compte est-il réellement restreint ? (faux pour un administrateur, même si le drapeau est posé) */
    public function estLimite(Utilisateurs $u): bool
    {
        return (bool) $u->acces_limite && !$u->estAdministrateur();
    }

    /** [partie => niveau] accordées à ce compte (vide si accès complet). */
    public function modulesDe(Utilisateurs $u): array
    {
        if (!$u->acces_limite) {
            return [];
        }

        return $u->loadMissing('accesModules')->accesModules->pluck('niveau', 'module')->all();
    }

    // ------------------------------------------------------------ Permissions

    /** Toutes les permissions que le catalogue pilote (consulter ou gérer). */
    public function permissionsPilotees(): array
    {
        $codes = [];
        foreach ($this->catalogue() as $conf) {
            foreach ($conf['permissions'] ?? [] as $liste) {
                $codes = array_merge($codes, $liste);
            }
        }

        return array_values(array_unique($codes));
    }

    /** Les permissions que donnent les parties accordées (« gérer » inclut « consulter »). */
    public function permissionsAccordees(Utilisateurs $u): array
    {
        $codes = [];
        foreach ($this->modulesDe($u) as $module => $niveau) {
            $conf = $this->catalogue()[$module] ?? null;
            if (!$conf) {
                continue;
            }
            $codes = array_merge($codes, $conf['permissions']['consulter'] ?? []);
            if ($niveau === AccesModule::GERER) {
                $codes = array_merge($codes, $conf['permissions']['gerer'] ?? []);
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * La permission, une fois l'accès limité pris en compte. Pour les
     * permissions pilotées par une partie, c'est la partie qui décide, jamais
     * le rôle : sinon un compte « chèques en consultation » dont le rôle donne
     * gerer_cheques pourrait quand même enregistrer des chèques. Les autres
     * (gerer_utilisateurs...) restent celles du rôle.
     */
    public function permissionEffective(Utilisateurs $u, string $code, bool $parRole): bool
    {
        if (in_array($code, $this->permissionsAccordees($u), true)) {
            return true;
        }
        if (in_array($code, $this->permissionsPilotees(), true)) {
            return false;
        }

        return $parRole;
    }

    /** Liste de codes du rôle → liste réellement valable pour ce compte (affichée par /auth/me). */
    public function permissionsEffectives(Utilisateurs $u, array $codesDuRole): array
    {
        if (!$this->estLimite($u)) {
            return $codesDuRole;
        }
        $pilotees = $this->permissionsPilotees();
        $conservees = array_filter($codesDuRole, fn ($code) => !in_array($code, $pilotees, true));

        return array_values(array_unique(array_merge($conservees, $this->permissionsAccordees($u))));
    }

    // --------------------------------------------------------------- Requêtes

    private static function commence(string $chemin, string $prefixe): bool
    {
        return $chemin === $prefixe || str_starts_with($chemin, $prefixe . '/');
    }

    /** La partie à laquelle appartient une adresse de l'API (sans « api/ »), la plus précise d'abord. */
    public function moduleDeChemin(string $chemin): ?string
    {
        $trouve = null;
        $longueur = -1;
        foreach ($this->catalogue() as $module => $conf) {
            foreach ($conf['prefixes'] as $prefixe) {
                if (self::commence($chemin, $prefixe) && strlen($prefixe) > $longueur) {
                    $trouve = $module;
                    $longueur = strlen($prefixe);
                }
            }
        }

        return $trouve;
    }

    private function estLecturePost(string $module, string $chemin, string $methode): bool
    {
        if ($methode !== 'POST') {
            return false;
        }
        foreach ($this->catalogue()[$module]['lectures_post'] ?? [] as $motif) {
            if (fnmatch($motif, $chemin)) {
                return true;
            }
        }

        return false;
    }

    /** Cette requête est-elle permise à ce compte ? `chemin` : l'adresse sans « api/ ». */
    public function autorise(Utilisateurs $u, string $methode, string $chemin): bool
    {
        if (!$this->estLimite($u)) {
            return true;
        }
        $chemin = trim($chemin, '/');

        foreach (config('acces_modules.toujours') as $prefixe) {
            if (self::commence($chemin, $prefixe)) {
                return true;
            }
        }

        $modules = $this->modulesDe($u);

        $traitement = config('acces_modules.traitement');
        foreach ($traitement['prefixes'] as $prefixe) {
            if (self::commence($chemin, $prefixe)) {
                return !empty(array_intersect($traitement['modules'], array_keys($modules)));
            }
        }

        $module = $this->moduleDeChemin($chemin);
        if ($module === null || !isset($modules[$module])) {
            return false;
        }

        $ecriture = !in_array($methode, self::METHODES_LECTURE, true) && !$this->estLecturePost($module, $chemin, $methode);

        return !$ecriture || $modules[$module] === AccesModule::GERER;
    }

    /** La personne a-t-elle cette partie (au moins en consultation) ? Vrai pour un compte à accès complet. */
    public function aLaPartie(Utilisateurs $u, string $module): bool
    {
        return !$this->estLimite($u) || isset($this->modulesDe($u)[$module]);
    }

    // ---------------------------------------------------------- Écran de saisie

    /**
     * Valide les parties saisies à l'écran : [['module' => 'cheques', 'niveau' => 'gerer'], ...]
     * → ['cheques' => 'gerer']. Une partie inconnue ou un niveau qu'elle ne
     * propose pas est refusé, jamais ignoré en silence.
     */
    public function normaliser(array $entrees): array
    {
        $resultat = [];
        foreach ($entrees as $entree) {
            $module = $entree['module'] ?? null;
            $niveau = $entree['niveau'] ?? null;
            $conf = $this->catalogue()[$module] ?? null;
            if (!$conf) {
                throw ValidationException::withMessages(['acces_modules' => "Partie inconnue : {$module}."]);
            }
            if (!in_array($niveau, $conf['niveaux'], true)) {
                throw ValidationException::withMessages(['acces_modules' => "Le niveau « {$niveau} » n'existe pas pour la partie « {$module} »."]);
            }
            $resultat[$module] = $niveau;
        }

        return $resultat;
    }

    /** Pose l'accès d'un compte : complet (limite = faux, parties effacées) ou limité aux parties données. */
    public function appliquer(Utilisateurs $u, bool $limite, array $modules): void
    {
        if ($limite && empty($modules)) {
            throw ValidationException::withMessages(['acces_modules' => 'Choisissez au moins une partie, ou donnez un accès complet.']);
        }

        $u->forceFill(['acces_limite' => $limite])->save();
        AccesModule::where('utilisateur_id', $u->id)->delete();
        if ($limite) {
            foreach ($modules as $module => $niveau) {
                AccesModule::create(['utilisateur_id' => $u->id, 'module' => $module, 'niveau' => $niveau]);
            }
        }
        $u->unsetRelation('accesModules');
    }

    /** Ce que reçoit le navigateur (/auth/me) pour adapter le menu et le tableau de bord. */
    public function profilPour(Utilisateurs $u): array
    {
        $limite = $this->estLimite($u);

        return ['limite' => $limite, 'modules' => $limite ? $this->modulesDe($u) : (object) []];
    }
}
