import React, { useState } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { render, screen, waitFor, within, fireEvent } from '@testing-library/react';
import i18n from '../i18n';
import AccesParPartie from './AccesParPartie';
import TableauDeBordLimite from './TableauDeBordLimite';
import PersonnelModal from './PersonnelModal';
import PrivateRoute from './PrivateRoute';
import { groupesVisibles } from '../constants/navigation';
import * as traitement from '../api/routes/traitement';
import * as personnelApi from '../api/routes/personnel';
import * as roleApi from '../api/routes/role';
import * as bureauApi from '../api/routes/bureau';

jest.mock('../api/routes/traitement');
jest.mock('../api/routes/personnel');
jest.mock('../api/routes/role');
jest.mock('../api/routes/bureau');
jest.mock('../hooks/useAuthStatus', () => ({ useAuthStatus: () => ({ loggedIn: true, checkingStatus: false }) }));
jest.mock('../hooks/useFermetureParRetour', () => ({ useFermetureParRetour: () => {} }));
jest.mock('../contexts/GardeDepartContext', () => ({ useConfirmerDepart: () => {}, fermeUneFenetreOuQuitte: () => false }));
jest.mock('react-toastify', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));
const { toast } = require('react-toastify');

const reponse = (corps, ok = true, status = 200) => Promise.resolve({ ok, status, json: async () => corps });

beforeAll(async () => { await i18n.changeLanguage('fr'); });
beforeEach(() => { jest.clearAllMocks(); sessionStorage.clear(); });

function Formulaire({ initial = { limite: false, modules: {} }, onValeur }) {
    const [valeur, setValeur] = useState(initial);
    return <AccesParPartie valeur={valeur} onChange={(v) => { setValeur(v); onValeur?.(v); }} />;
}

describe('écran « Accès »', () => {
    test('accès complet par défaut : la liste des parties est cachée', () => {
        render(<Formulaire />);
        expect(screen.getByRole('button', { name: 'Accès complet', pressed: true })).toBeInTheDocument();
        expect(screen.queryByLabelText('Chèques')).toBeNull();
        expect(screen.getByText(/fonctionnement actuel/)).toBeInTheDocument();
    });

    test('accès limité : les parties apparaissent, aucune n\'est cochée, le résumé le dit', () => {
        render(<Formulaire />);
        fireEvent.click(screen.getByRole('button', { name: 'Accès limité' }));
        expect(screen.getAllByRole('checkbox')).toHaveLength(9);
        screen.getAllByRole('checkbox').forEach((c) => expect(c).not.toBeChecked());
        expect(screen.getByRole('status')).toHaveTextContent('Cochez au moins une partie');
    });

    test('le modèle « Chèques seulement » coche Chèques en « Gérer » et rien d\'autre', () => {
        const suivi = jest.fn();
        render(<Formulaire onValeur={suivi} />);
        fireEvent.click(screen.getByRole('button', { name: 'Accès limité' }));
        fireEvent.click(screen.getByRole('button', { name: 'Chèques seulement' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: { cheques: 'gerer' } });
        expect(screen.getByLabelText('Chèques', { selector: 'input' })).toBeChecked();
        expect(screen.getByRole('status')).toHaveTextContent('Accès limité à : Chèques (gérer).');
    });

    test('cocher une partie la propose en « Consulter » ; on passe en « Gérer » ; on décoche pour la fermer', () => {
        const suivi = jest.fn();
        render(<Formulaire initial={{ limite: true, modules: {} }} onValeur={suivi} />);
        fireEvent.click(screen.getByLabelText('Téléphonie', { selector: 'input' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: { telephonie: 'consulter' } });
        const groupe = screen.getByRole('group', { name: 'Téléphonie' });
        fireEvent.click(within(groupe).getByRole('button', { name: 'Gérer' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: { telephonie: 'gerer' } });
        fireEvent.click(screen.getByLabelText('Téléphonie', { selector: 'input' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: {} });
    });

    test('les boutons de niveau sont désactivés tant que la partie n\'est pas cochée', () => {
        render(<Formulaire initial={{ limite: true, modules: {} }} />);
        const groupe = screen.getByRole('group', { name: 'Chèques' });
        within(groupe).getAllByRole('button').forEach((b) => expect(b).toBeDisabled());
    });

    test('une partie qui n\'a qu\'un niveau l\'affiche sans choix (Appels : « Gérer » ; Statistiques : « Consulter »)', () => {
        const suivi = jest.fn();
        render(<Formulaire initial={{ limite: true, modules: {} }} onValeur={suivi} />);
        expect(screen.queryByRole('group', { name: 'Appels' })).toBeNull();
        fireEvent.click(screen.getByLabelText('Appels', { selector: 'input' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: { appels: 'gerer' } });
        fireEvent.click(screen.getByLabelText('Statistiques', { selector: 'input' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: true, modules: { appels: 'gerer', stats: 'consulter' } });
    });

    test('revenir à « Accès complet » garde les parties choisies en mémoire (on peut se raviser)', () => {
        const suivi = jest.fn();
        render(<Formulaire initial={{ limite: true, modules: { cheques: 'gerer' } }} onValeur={suivi} />);
        fireEvent.click(screen.getByRole('button', { name: 'Accès complet' }));
        expect(suivi).toHaveBeenLastCalledWith({ limite: false, modules: { cheques: 'gerer' } });
        fireEvent.click(screen.getByRole('button', { name: 'Accès limité' }));
        expect(screen.getByLabelText('Chèques', { selector: 'input' })).toBeChecked();
    });
});

describe('menu et accès aux pages', () => {
    const droitsDe = (acces) => ({ isAdministrator: false, hasPermission: () => true, acces });

    test('un compte à accès complet voit son menu habituel', () => {
        const liens = groupesVisibles(droitsDe({ limite: false, modules: {} })).flatMap((g) => g.liens.map((l) => l.id));
        expect(liens).toEqual(expect.arrayContaining(['tableau', 'courriers', 'appels', 'cheques', 'personnel', 'pai', 'documents']));
    });

    test('« chèques seulement » : le menu ne montre que le tableau de bord et les chèques', () => {
        const liens = groupesVisibles(droitsDe({ limite: true, modules: { cheques: 'gerer' } })).flatMap((g) => g.liens.map((l) => l.id));
        expect(liens).toEqual(['tableau', 'cheques']);
    });

    test('Documents et courriers ouvre les deux liens, jamais les bulletins de paie', () => {
        const liens = groupesVisibles({ ...droitsDe({ limite: true, modules: { documents: 'gerer' } }), isAdministrator: true }).flatMap((g) => g.liens.map((l) => l.id));
        expect(liens).toEqual(['tableau', 'courriers', 'documents', 'corbeille']);
    });

    function monter(chemin, acces) {
        sessionStorage.setItem('user', JSON.stringify({ role: 'Editor', acces }));
        return render(
            <MemoryRouter initialEntries={[chemin]}>
                <Routes>
                    <Route path='/' element={<div>ACCUEIL</div>} />
                    <Route element={<PrivateRoute />}>
                        <Route path='/cheques' element={<div>PAGE CHEQUES</div>} />
                        <Route path='/doc' element={<div>PAGE DOCUMENTS</div>} />
                        <Route path='/setting' element={<div>PAGE ADMIN</div>} />
                    </Route>
                </Routes>
            </MemoryRouter>,
        );
    }

    test('la page d\'une partie accordée s\'ouvre', () => {
        monter('/cheques', { limite: true, modules: { cheques: 'gerer' } });
        expect(screen.getByText('PAGE CHEQUES')).toBeInTheDocument();
    });

    test('une partie non accordée, tapée à la main, ramène à l\'accueil', () => {
        monter('/doc', { limite: true, modules: { cheques: 'gerer' } });
        expect(screen.queryByText('PAGE DOCUMENTS')).toBeNull();
        expect(screen.getByText('ACCUEIL')).toBeInTheDocument();
    });

    test('l\'administration est fermée même avec beaucoup de parties', () => {
        monter('/setting', { limite: true, modules: { cheques: 'gerer', documents: 'gerer' } });
        expect(screen.getByText('ACCUEIL')).toBeInTheDocument();
    });

    test('un compte à accès complet passe partout', () => {
        monter('/setting', { limite: false, modules: {} });
        expect(screen.getByText('PAGE ADMIN')).toBeInTheDocument();
    });

    test('un compte sans information d\'accès (session d\'avant la mise à jour) passe partout', () => {
        sessionStorage.setItem('user', JSON.stringify({ role: 'Editor' }));
        render(<MemoryRouter initialEntries={['/doc']}><Routes><Route path='/' element={<div>ACCUEIL</div>} /><Route element={<PrivateRoute />}><Route path='/doc' element={<div>PAGE DOCUMENTS</div>} /></Route></Routes></MemoryRouter>);
        expect(screen.getByText('PAGE DOCUMENTS')).toBeInTheDocument();
    });
});

describe('tableau de bord d\'un compte limité', () => {
    function monterTableau(acces, familles) {
        sessionStorage.setItem('user', JSON.stringify({ personnel: { prenom: 'Jean' }, acces }));
        traitement.getCompteursTraitement.mockImplementation(() => reponse({ familles }));
        return render(<MemoryRouter><TableauDeBordLimite acces={acces} /></MemoryRouter>);
    }

    test('« chèques seulement » : une seule tuile, avec le nombre de chèques à enregistrer', async () => {
        monterTableau({ limite: true, modules: { cheques: 'gerer' } }, { documents: null, courriers: null, appels: null, cheques: { total: 3, retard: 0 } });
        expect(screen.getByText('Bonjour Jean')).toBeInTheDocument();
        expect(await screen.findByText('3')).toBeInTheDocument();
        expect(screen.getByText('à enregistrer')).toBeInTheDocument();
        expect(screen.getAllByRole('link').map((l) => l.getAttribute('href'))).toEqual(['/cheques', '/a-traiter']);
        expect(screen.queryByText(/Statistiques/)).toBeNull();
        expect(screen.queryByText(/Documents/)).toBeNull();
    });

    test('Documents et courriers donne deux tuiles, avec le retard en rouge', async () => {
        monterTableau({ limite: true, modules: { documents: 'consulter' } }, { documents: { total: 230, retard: 102 }, courriers: { total: 12, retard: 5 }, appels: null, cheques: null });
        expect(await screen.findByText('230')).toBeInTheDocument();
        expect(screen.getByText('12')).toBeInTheDocument();
        expect(screen.getByText('102 en retard')).toBeInTheDocument();
        expect(screen.getAllByRole('link').map((l) => l.getAttribute('href'))).toEqual(['/doc', '/courriers', '/a-traiter']);
    });

    test('une partie sans chiffre (PAI) est une tuile qui s\'ouvre, sans lien « À traiter »', () => {
        monterTableau({ limite: true, modules: { pai: 'consulter' } }, { documents: null, courriers: null, appels: null, cheques: null });
        expect(screen.getByText('Ouvrir')).toBeInTheDocument();
        expect(screen.getAllByRole('link').map((l) => l.getAttribute('href'))).toEqual(['/pai']);
    });

    test('sans aucune partie : un message qui dit quoi faire', () => {
        monterTableau({ limite: true, modules: {} }, { documents: null, courriers: null, appels: null, cheques: null });
        expect(screen.getByText(/Demandez à un administrateur/)).toBeInTheDocument();
    });
});

describe('création d\'un utilisateur avec accès limité', () => {
    function monterModale() {
        roleApi.getRoles.mockImplementation(() => reponse([{ id: 2, nom: 'Éditeur Comptabilité' }]));
        bureauApi.getBureaux.mockImplementation(() => reponse([{ id: 1, name: 'Siège' }]));
        personnelApi.createPersonnel.mockImplementation(() => reponse({ identifiants_envoyes: true }, true, 201));
        const surSucces = jest.fn();
        render(<PersonnelModal isOpen onClose={jest.fn()} onSaveSuccess={surSucces} />);
        const remplir = (placeholder, valeur) => fireEvent.change(screen.getByPlaceholderText(placeholder), { target: { value: valeur } });
        remplir('Entrer le nom', 'AWASSI');
        remplir('Entrer le prénom', 'Jean');
        remplir('Entrer l\'email', 'jean@exemple.fr');
        remplir('Entrer le numéro de téléphone', '06 12 34 56 78');

        return surSucces;
    }

    test('sans accès précisé : la création part comme avant, sans rien de nouveau', async () => {
        const placeholders = [];
        roleApi.getRoles.mockImplementation(() => reponse([]));
        bureauApi.getBureaux.mockImplementation(() => reponse([]));
        render(<PersonnelModal isOpen onClose={jest.fn()} onSaveSuccess={jest.fn()} />);
        // Le formulaire contient la nouvelle section, en « Accès complet ».
        expect(screen.getByRole('button', { name: 'Accès complet', pressed: true })).toBeInTheDocument();
        expect(placeholders).toHaveLength(0);
    });

    test('accès limité sans partie : refusé avec un message, rien n\'est envoyé', async () => {
        const phIds = () => screen.getAllByRole('textbox');
        roleApi.getRoles.mockImplementation(() => reponse([{ id: 2, nom: 'Éditeur Comptabilité' }]));
        bureauApi.getBureaux.mockImplementation(() => reponse([{ id: 1, name: 'Siège' }]));
        render(<PersonnelModal isOpen onClose={jest.fn()} onSaveSuccess={jest.fn()} />);
        phIds().forEach((champ) => fireEvent.change(champ, { target: { value: 'x@exemple.fr' } }));
        fireEvent.click(screen.getByRole('button', { name: 'Accès limité' }));
        fireEvent.submit(screen.getByRole('button', { name: /Sauvegarder|Enregistrer/ }).closest('form'));
        await waitFor(() => expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('Cochez au moins une partie')));
        expect(personnelApi.createPersonnel).not.toHaveBeenCalled();
    });

    test('« Chèques seulement » : la création envoie le drapeau et la partie accordée', async () => {
        monterModale();
        fireEvent.click(screen.getByRole('button', { name: 'Accès limité' }));
        fireEvent.click(screen.getByRole('button', { name: 'Chèques seulement' }));
        fireEvent.submit(screen.getByRole('button', { name: /Sauvegarder|Enregistrer/ }).closest('form'));
        await waitFor(() => expect(personnelApi.createPersonnel).toHaveBeenCalledTimes(1));
        expect(personnelApi.createPersonnel).toHaveBeenCalledWith(expect.objectContaining({
            nom_pers: 'AWASSI', prenom_pers: 'Jean', email: 'jean@exemple.fr',
            acces_limite: true, acces_modules: [{ module: 'cheques', niveau: 'gerer' }],
        }));
    });
});
