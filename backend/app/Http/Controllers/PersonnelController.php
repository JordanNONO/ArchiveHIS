<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mail\PersonnelCredentialsMail;
use App\Mail\PersonnelEmailChangedMail;
use App\Mail\PersonnelRoleChangedMail;
use App\Models\Personnels;
use App\Models\RegenerationMotDePasse;
use App\Models\RoleUsers;
use App\Models\Utilisateurs;
use App\Models\UserRole;
use App\Services\AccesParPartie;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PersonnelController extends Controller
{
    /**
     * Format téléphone français : 0X XX XX XX XX ou +33 X XX XX XX XX, séparateurs espace/point/tiret optionnels.
     */
    private const REGEX_TEL_FR = '/^(?:0|\+33\s?)[1-9](?:[\s.-]?\d{2}){4}$/';

    /**
     * Compte administrateur historique (fondateur), protégé contre toute
     * modification/suppression par un autre membre du personnel — même un
     * "Éditeur Administratif" avec gerer_utilisateurs — pour éviter qu'il ne
     * se retrouve lui-même verrouillé hors de l'application.
     */
    private const UTILISATEUR_ID_ADMIN_PROTEGE = 1;

    private function bloquerSiCiblageAdminProtege(int $utilisateurCibleId): ?\Illuminate\Http\JsonResponse
    {
        if ($utilisateurCibleId === self::UTILISATEUR_ID_ADMIN_PROTEGE && auth('api')->id() !== self::UTILISATEUR_ID_ADMIN_PROTEGE) {
            return response()->json(['error' => "Ce compte administrateur ne peut être modifié ou supprimé que par lui-même."], 403);
        }
        return null;
    }

    /**
     * Vrai si ce compte est le seul à porter le rôle SUPER_ADMIN : le
     * supprimer (ou lui retirer ce rôle) laisserait l'application sans
     * personne capable de tout administrer.
     */
    private function estDernierSuperAdmin(int $utilisateurId): bool
    {
        $superAdmin = RoleUsers::where('code_role', 'SUPER_ADMIN')->first();
        if (!$superAdmin) {
            return false;
        }
        $porteurs = UserRole::where('role_id', $superAdmin->id)->pluck('utilisateur_id')->unique();

        return $porteurs->count() === 1 && (int) $porteurs->first() === $utilisateurId;
    }

    /** Les noms des rôles qui font un administrateur : jamais d'accès limité pour eux. */
    private const ROLES_ADMINISTRATEUR = ['Administrator', 'Super Administrateur'];

    private const REGLES_ACCES = [
        'acces_limite' => 'sometimes|boolean',
        'acces_modules' => 'sometimes|array',
        'acces_modules.*.module' => 'required|string',
        'acces_modules.*.niveau' => 'required|string',
    ];

    /**
     * Valide l'accès par partie saisi à l'écran AVANT toute écriture : une
     * erreur doit répondre 422 avec son message, pas se perdre dans le
     * « la création a échoué » d'une transaction annulée.
     *
     * @return array{0: bool, 1: array<string,string>} [accès limité ?, [partie => niveau]]
     */
    private function validerAcces(array $validated, iterable $idsRoles): array
    {
        $limite = (bool) ($validated['acces_limite'] ?? false);
        if (!$limite) {
            return [false, []];
        }
        if (RoleUsers::whereIn('id', collect($idsRoles))->whereIn('nom', self::ROLES_ADMINISTRATEUR)->exists()) {
            throw ValidationException::withMessages(['acces_limite' => 'Un administrateur ne peut pas avoir un accès limité.']);
        }
        $modules = app(AccesParPartie::class)->normaliser($validated['acces_modules'] ?? []);
        if (empty($modules)) {
            throw ValidationException::withMessages(['acces_modules' => 'Choisissez au moins une partie, ou donnez un accès complet.']);
        }

        return [true, $modules];
    }

    public function index()
    {
        $personnel = Personnels::with("bureau", "user.roles", "user.accesModules")->get()
            ->map(fn (Personnels $p) => $this->avecPhotoUrl($p));

        return response()->json($personnel, 200);
    }

    /**
     * photo est le chemin brut en base (voir $fillable) — cette transformation
     * (partagée avec connectes() ci-dessous) donne l'URL directement utilisable
     * dans un <img>, comme AuthController::me() le fait déjà pour l'utilisateur
     * courant.
     */
    private function avecPhotoUrl(Personnels $personnel): Personnels
    {
        $personnel->photo_url = $personnel->photo ? Storage::url($personnel->photo) : null;

        return $personnel;
    }

    /**
     * Comptes actuellement "en ligne" (requête authentifiée dans les 5 dernières
     * minutes — voir AuthPersonnelMiddleware), personnel interne comme comptes
     * dépôt (intervenant, bénéficiaire) confondus, avec leur rôle.
     */
    public function connectes()
    {
        $personnel = Personnels::with('bureau', 'user.roles')
            ->whereHas('user', function ($query) {
                $query->where('dernier_vu_le', '>=', now()->subMinutes(5));
            })
            ->get()
            ->sortByDesc(fn ($p) => $p->user?->dernier_vu_le)
            ->values()
            ->map(fn (Personnels $p) => $this->avecPhotoUrl($p));

        return response()->json($personnel, 200);
    }
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'nom_pers' => 'required|string',
            'prenom_pers' => 'required|string',
            'first_phone_pers' => ['required', 'string', 'regex:' . self::REGEX_TEL_FR],
            'email' => 'required|string|email|unique:utilisateurs,mail',
            'bureau_id' => 'required|exists:bureaux,id',
            'role_id' => 'required|exists:roles,id', // Assuming you have a 'roles' table with 'id' as primary key
            ...self::REGLES_ACCES,
        ]);
        [$accesLimite, $modulesAcces] = $this->validerAcces($validatedData, [$validatedData['role_id']]);
        $motDePasse = Str::password(12, symbols: false);

        try {
            DB::beginTransaction();
            $user = Utilisateurs::create([
                'nom' => $validatedData['nom_pers'] . ' ' . $validatedData['prenom_pers'],
                'mail' => $validatedData['email'],
                'password' => Hash::make($motDePasse),

            ]);
            UserRole::create([
                'role_id' => $validatedData['role_id'],
                'utilisateur_id' => $user->id,
            ]);
            if ($accesLimite) {
                app(AccesParPartie::class)->appliquer($user, true, $modulesAcces);
            }
            $personnel = Personnels::create([
                'utilisateur_id' => $user->id,
                'nom' => $validatedData['nom_pers'],
                'prenom' => $validatedData['prenom_pers'],
                'bureau_id' => $validatedData['bureau_id'],
                'first_phone' => $validatedData['first_phone_pers'],
            ]);

            DB::commit();

            $mailEnvoye = true;
            try {
                Mail::to($validatedData['email'])->send(
                    new PersonnelCredentialsMail($validatedData['prenom_pers'], $validatedData['email'], $motDePasse)
                );
            } catch (\Throwable $th) {
                report($th);
                $mailEnvoye = false;
            }

            return response()->json([
                ...$personnel->toArray(),
                'identifiants_envoyes' => $mailEnvoye,
            ], 201);
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);
            return response()->json(['error' => "La création du compte a échoué. Réessayez dans quelques instants."], 500);
        }
    }
    public function show()
    {
        $id = auth('api')->id();
        $personnel = Personnels::where('utilisateur_id', '=', $id)->first();
        return response()->json($personnel, 200);
    }
    public function updateProfile(Request $request)
    {
        $validate = $request->validate([
            'file' => 'required|mimetypes:image/png,image/jpg,image/jpeg|max:2048'
        ]);

        $id = auth('api')->id();

        $personnel = Personnels::where('utilisateur_id', $id)->first();

        if (!$personnel) {
            return response()->json(["message" => "Personnel not found"], 404);
        }

        if ($request->hasFile('file')) {
            try {
                if ($personnel->photo) {
                    Storage::disk('public')->delete($personnel->photo);
                }

                $file = $request->file('file');
                $path = $file->store('profile', 'public');

                $personnel->update(['photo' => $path]);

                return response()->json([
                    "message" => "Profile updated",
                    "personnel" => $personnel->fresh(),
                    "profile" => Storage::url($path),
                ], 200);
            } catch (\Exception $e) {
                return response()->json(["message" => "An error occurred while updating the profile"], 500);
            }
        }

        return response()->json(["message" => "File not provided"], 400);
    }
    public function update(Request $request)
    {
        $validatedData = $request->validate([
            'nom' => 'required|string',
            'prenom' => 'required|string',
            'sexe' => 'nullable|string',
            'date_naissance' => 'nullable|date',
            'lieu_naissance' => 'nullable|string',
            'statut_mat' => 'nullable|string',
            'lieu_residence' => 'required|string',
            'first_phone' => ['required', 'string', 'regex:' . self::REGEX_TEL_FR],
            'second_phone' => ['nullable', 'string', 'regex:' . self::REGEX_TEL_FR],
            'cni' => 'nullable|string',
            'lang' => 'nullable|string',
            'bibliographie' => 'nullable|string',
            'nb_enfant' => 'nullable|integer',
        ]);

        try {
            DB::beginTransaction();
            $id = auth('api')->id();
            $personnel = Personnels::where('utilisateur_id', $id)->first();

            if (!$personnel) {
                return response()->json(['error' => 'Personnel not found'], 404);
            }

            $personnel->update($validatedData);
            DB::commit();

            $updatedPersonnel = Personnels::where('utilisateur_id', $id)->first();

            return response()->json(['message' => 'Personnel mis à jour avec succès', 'personnel' => $updatedPersonnel], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);
            return response()->json(['error' => "La mise à jour a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    public function destroy()
    {
        // Route sans permission : n'importe quel compte connecté pouvait se
        // supprimer lui-même. Seul le compte fondateur garde cette possibilité.
        if (auth('api')->id() !== self::UTILISATEUR_ID_ADMIN_PROTEGE) {
            return response()->json(['error' => "Vous ne pouvez pas supprimer votre propre compte."], 403);
        }

        try {
            DB::beginTransaction();
            $id = auth('api')->id();
            $personnel = Personnels::where('utilisateur_id', '=', $id)->firstOrFail();
            $user = Utilisateurs::findOrFail($personnel->utilisateur_id);
            $user->delete();
            $personnel->delete();
            DB::commit();
            return response()->json(['message' => 'Personnel supprimé avec succès'], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);
            return response()->json(['error' => "La suppression a échoué. Réessayez dans quelques instants."], 500);
        }
    }

    public function updateById(Request $request, int $id)
    {
        $personnel = Personnels::findOrFail($id);

        if ($reponse = $this->bloquerSiCiblageAdminProtege($personnel->utilisateur_id)) {
            return $reponse;
        }

        $validatedData = $request->validate([
            'nom' => 'sometimes|string',
            'prenom' => 'sometimes|string',
            'bureau_id' => 'sometimes|exists:bureaux,id',
            'role_ids' => 'sometimes|array',
            'role_ids.*' => 'integer|exists:roles,id',
            'email' => ['sometimes', 'string', 'email', Rule::unique('utilisateurs', 'mail')->ignore($personnel->utilisateur_id)],
            'first_phone' => ['sometimes', 'string', 'regex:' . self::REGEX_TEL_FR],
            ...self::REGLES_ACCES,
        ]);

        $utilisateur = Utilisateurs::find($personnel->utilisateur_id);
        // Les rôles qui seront ceux du compte après cette modification.
        $rolesApres = $validatedData['role_ids'] ?? ($utilisateur ? $utilisateur->roles()->pluck('roles.id')->all() : []);
        $accesModifie = array_key_exists('acces_limite', $validatedData);
        [$accesLimite, $modulesAcces] = $accesModifie ? $this->validerAcces($validatedData, $rolesApres) : [false, []];
        $ancienEmail = $utilisateur?->mail;
        $emailModifie = isset($validatedData['email']) && $validatedData['email'] !== $ancienEmail;
        $anciensNomsRoles = $utilisateur ? $utilisateur->roles()->pluck('nom')->toArray() : [];
        $roleReellementChange = false;
        $motDePasseGenere = null;

        try {
            DB::beginTransaction();
            $personnel->update(collect($validatedData)->except(['role_ids', 'email', 'acces_limite', 'acces_modules'])->toArray());

            if ($emailModifie) {
                $utilisateur->update(['mail' => $validatedData['email']]);
            }

            // sync() plutôt qu'un delete()+create() d'une seule ligne : une
            // personne peut désormais cumuler plusieurs rôles (ex: un service
            // + Éditeur Administratif) — sync() ajoute/retire en une seule
            // opération sur la relation belongsToMany déjà en place.
            if (isset($validatedData['role_ids'])) {
                $resultatSync = $utilisateur->roles()->sync($validatedData['role_ids']);
                $roleReellementChange = !empty($resultatSync['attached']) || !empty($resultatSync['detached']);

                // Le mot de passe n'étant jamais stocké en clair (voir
                // PersonnelCredentialsMail), impossible de rappeler l'ancien à
                // la personne dont le rôle change : un nouveau est généré ici,
                // uniquement quand le rôle a réellement changé (pas à chaque
                // sauvegarde du formulaire "Modifier" si rien n'a bougé).
                if ($roleReellementChange) {
                    $motDePasseGenere = Str::password(12, symbols: false);
                    $utilisateur->update(['password' => Hash::make($motDePasseGenere)]);
                }
            }

            if ($accesModifie && $utilisateur) {
                app(AccesParPartie::class)->appliquer($utilisateur, $accesLimite, $modulesAcces);
            }

            DB::commit();
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);
            return response()->json(['error' => "La mise à jour a échoué. Réessayez dans quelques instants."], 500);
        }

        // Best-effort, hors transaction : la mise à jour est déjà actée, un
        // souci d'e-mail (SMTP indisponible...) ne doit pas la faire échouer.
        $emailActuel = $emailModifie ? $validatedData['email'] : $ancienEmail;

        if ($emailModifie) {
            try {
                Mail::to($emailActuel)->send(
                    new PersonnelEmailChangedMail($personnel->prenom, $validatedData['email'], $ancienEmail)
                );
            } catch (\Throwable $th) {
                report($th);
            }
        }

        if ($roleReellementChange && $emailActuel) {
            $nouveauxNomsRoles = $utilisateur->roles()->pluck('nom')->toArray();
            try {
                Mail::to($emailActuel)->send(new PersonnelRoleChangedMail(
                    $personnel->prenom,
                    $emailActuel,
                    $motDePasseGenere,
                    $anciensNomsRoles,
                    $nouveauxNomsRoles,
                    $this->explicationPourRoles($validatedData['role_ids']),
                ));
            } catch (\Throwable $th) {
                report($th);
            }
        }

        return response()->json($personnel->fresh('bureau', 'user.roles'), 200);
    }

    /**
     * Courte phrase "ce que ça change concrètement", par type de rôle
     * attribué (voir PersonnelRoleChangedMail) — priorité au plus large accès
     * (Administrateur avant Éditeur avant Lecteur) quand plusieurs rôles sont
     * cumulés. Retourne null pour un rôle personnalisé sans description
     * prévue, plutôt qu'un texte générique inventé.
     */
    private function explicationPourRoles(array $roleIds): ?string
    {
        $codes = RoleUsers::whereIn('id', $roleIds)->pluck('code_role')->toArray();

        if (in_array('ADMIN', $codes, true)) {
            return "Concrètement : vous avez désormais accès à l'ensemble de l'application, y compris la gestion des utilisateurs, des rôles et des permissions.";
        }
        if (collect($codes)->contains(fn ($code) => str_starts_with((string) $code, 'EDITOR_'))) {
            return "Concrètement : vous pouvez créer, valider et archiver les documents de votre service.";
        }
        if (collect($codes)->contains(fn ($code) => str_starts_with((string) $code, 'RS'))) {
            return "Concrètement : vous pouvez traiter les documents dont votre secteur a la charge.";
        }
        if (in_array('VIEWER', $codes, true)) {
            return "Concrètement : vous pouvez consulter les archives, en lecture seule.";
        }

        return null;
    }

    /**
     * Régénère le mot de passe d'un personnel et le lui renvoie par e-mail —
     * seul recours quand quelqu'un a perdu/jamais reçu l'e-mail initial
     * (voir store()) : le mot de passe n'étant jamais stocké en clair,
     * l'admin ne peut pas le consulter ni le renvoyer tel quel.
     */
    public function regenererMotDePasse(int $id)
    {
        $personnel = Personnels::with('user')->findOrFail($id);

        if ($reponse = $this->bloquerSiCiblageAdminProtege($personnel->utilisateur_id)) {
            return $reponse;
        }

        $utilisateur = $personnel->user;
        if (!$utilisateur) {
            return response()->json(['error' => "Ce personnel n'a pas de compte de connexion associé."], 422);
        }

        $motDePasse = Str::password(12, symbols: false);
        $utilisateur->update(['password' => Hash::make($motDePasse)]);

        RegenerationMotDePasse::create([
            'utilisateur_id' => $utilisateur->id,
            'regenere_par_id' => auth('api')->id(),
        ]);

        try {
            Mail::to($utilisateur->mail)->send(
                new PersonnelCredentialsMail($personnel->prenom, $utilisateur->mail, $motDePasse)
            );
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['error' => "Le mot de passe a été régénéré, mais l'envoi de l'e-mail a échoué. Réessayez."], 500);
        }

        return response()->json(['message' => 'Nouveau mot de passe envoyé par e-mail.'], 200);
    }

    public function destroyById(int $id)
    {
        $personnel = Personnels::findOrFail($id);

        if ($reponse = $this->bloquerSiCiblageAdminProtege($personnel->utilisateur_id)) {
            return $reponse;
        }

        // Le compte fondateur garde la main sur tout, y compris ces deux cas.
        $estFondateur = auth('api')->id() === self::UTILISATEUR_ID_ADMIN_PROTEGE;

        if (!$estFondateur && $personnel->utilisateur_id === auth('api')->id()) {
            return response()->json(['error' => "Vous ne pouvez pas supprimer votre propre compte."], 403);
        }

        if (!$estFondateur && $this->estDernierSuperAdmin($personnel->utilisateur_id)) {
            return response()->json(['error' => "C'est le dernier Super Administrateur : attribuez ce rôle à quelqu'un d'autre avant de supprimer ce compte."], 403);
        }

        try {
            DB::beginTransaction();
            $user = Utilisateurs::find($personnel->utilisateur_id);
            $personnel->delete();
            if ($user) {
                $user->delete();
            }
            DB::commit();
            return response()->json(['message' => 'Personnel supprimé avec succès'], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);
            return response()->json(['error' => "La suppression a échoué. Réessayez dans quelques instants."], 500);
        }
    }
}
