<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Personnels;
use App\Models\Utilisateurs;
use App\Support\Espaces;
use App\Support\MotDePasse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function authenticate(Request $request)
    {
        $validatedData = $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ]);
        $admin_cred = ['mail' => $validatedData['login'], 'password' => $validatedData['password']];
        // Le compte est cherché dans l'espace choisi (voir EspaceMiddleware) ; l'espace est
        // inscrit dans le jeton : c'est lui, non modifiable, qui cloisonne ensuite les données.
        $token = auth('api')->claims(['espace' => Espaces::code()])->attempt($admin_cred);
        if (!$token) {
            return response()->json(['message' => 'Identifiants incorrects'], 401);
        }
        return $this->respondWithToken($token);
    }

    public function logout(Request $request)
    {
        auth("api")->logout();
        return response()->json(["message" => "Déauthentification réussie"]);
    }

    public function me()
    {
        $user = auth("api")->user();
        $roles = $user->roles()->with('permissions')->get();
        $role = $roles->pluck('nom')->first();
        $personnel = Personnels::where("utilisateur_id", $user->id)->first();

        if (!$personnel) {
            return response()->json([
                'message' => 'Personnel not found',
            ], 404);
        }

        $photoUrl = $personnel->photo ? Storage::url($personnel->photo) : null;

        return response()->json([
            'user' => $user,
            'profile' => $photoUrl,
            'personnel' => $personnel,
            'role' => $role,
            // Compte à accès limité : seules les permissions valables avec ses parties (voir AccesParPartie).
            'permissions' => app(\App\Services\AccesParPartie::class)->permissionsEffectives($user, $roles->pluck('permissions')->flatten()->pluck('code_perm')->unique()->values()->all()),
            'acces' => app(\App\Services\AccesParPartie::class)->profilPour($user),
            'token' => JWTAuth::refresh(),
            'espace' => Espaces::tous()[Espaces::courant()] ?? null,
        ]);
    }

    /** Les espaces proposés à l'ouverture du site (avant la connexion). */
    public function espaces()
    {
        // Public : jamais le nom des bases de données, seulement ce que la page de choix affiche.
        return response()->json(['espaces' => array_values(array_map(fn ($e) => collect($e)->except('database')->all(), Espaces::tous()))]);
    }

    /**
     * Un Super Administrateur change d'espace sans se reconnecter : nouveau jeton
     * portant l'autre espace. Les autres comptes appartiennent à un seul espace.
     */
    public function changerEspace(Request $request)
    {
        $utilisateur = auth('api')->user();
        $v = $request->validate(['espace' => 'required|string|max:40']);
        if (!$utilisateur->estSuperAdministrateur()) {
            return response()->json(['message' => 'Votre compte appartient à un seul espace.'], 403);
        }
        // Chaque espace a sa base : le compte d'un autre espace est celui du Super Administrateur
        // qui porte le MÊME e-mail dans cette base (créé par espaces:initialiser).
        $mail = $utilisateur->mail;
        $avant = Espaces::courant();
        Espaces::activerParCode($v['espace']);
        if (Espaces::code() !== $v['espace']) {
            Espaces::activerParId($avant);

            return response()->json(['message' => 'Espace inconnu.'], 404);
        }
        $cible = Utilisateurs::where('mail', $mail)->first();
        if (!$cible || !$cible->estSuperAdministrateur()) {
            Espaces::activerParId($avant);

            return response()->json(['message' => "Votre compte n'existe pas dans cet espace."], 403);
        }

        return response()->json([
            'token' => JWTAuth::claims(['espace' => Espaces::code()])->fromUser($cible),
            'espace' => Espaces::tous()[Espaces::courant()],
        ]);
    }

    public function update(Request $request)
    {
        $utilisateur = auth("api")->user();
        // L'e-mail sert d'identifiant : le changer, comme changer le mot de
        // passe, exige le mot de passe actuel — sinon une session restée
        // ouverte suffit à prendre le compte.
        $changeIdentifiants = $request->filled('password') || $request->input('email') !== $utilisateur->mail;

        $validatedData = $request->validate([
            'email' => 'required|email|unique:utilisateurs,mail,' . $utilisateur->id,
            'password' => ['nullable', 'string', MotDePasse::regle()],
            'current_password' => $changeIdentifiants ? 'required|string|current_password:api' : 'nullable',
        ], [
            'current_password.required' => 'Saisissez votre mot de passe actuel pour confirmer.',
            'current_password.current_password' => 'Le mot de passe actuel est incorrect.',
        ]);

        $data = ['mail' => $validatedData['email']];

        if (!empty($validatedData['password'])) {
            $data['password'] = Hash::make($validatedData['password']);
        }

        $utilisateur->update($data);

        return response()->json(['message' => 'Informations de connexion mises à jour avec succès'], 200);
    }
    public function refresh()
    {
        return $this->respondWithToken(JWTAuth::refresh());
    }

    protected function respondWithToken($token)
    {
        return response()->json([
            'token' => $token,
            'token_type' => 'bearer',
            "message" => "Connexion réussie",
            'expires_in' => JWTAuth::factory()->getTTL() * 60
        ]);
    }
}
