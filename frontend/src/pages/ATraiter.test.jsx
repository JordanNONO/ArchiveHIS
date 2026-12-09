import React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { render, screen, waitFor, within, fireEvent } from '@testing-library/react';
import i18n from '../i18n';
import ATraiter from './ATraiter';
import * as traitement from '../api/routes/traitement';
import * as appel from '../api/routes/appel';
import * as cheque from '../api/routes/cheque';
import * as docApi from '../api/routes/document';

jest.mock('../api/routes/traitement');
jest.mock('../api/routes/appel');
jest.mock('../api/routes/cheque');
jest.mock('../api/routes/document');
// Les toasts s'affichent dans un conteneur que ce test ne monte pas : on les espionne.
jest.mock('react-toastify', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));
const { toast } = require('react-toastify');

const reponse = (corps, ok = true) => Promise.resolve({ ok, status: ok ? 200 : 422, json: async () => corps });

const heuresAvant = (h) => new Date(Date.now() - h * 3600000).toISOString();

const COMPTEURS = {
    familles: {
        documents: { total: 230, retard: 102 },
        courriers: { total: 2, retard: 1 },
        appels: { total: 2, retard: 1 },
        cheques: { total: 1, retard: 0 },
    },
    droits: {
        familles: { documents: true, courriers: true, appels: true, cheques: true },
        relancer: { documents: true, courriers: true, appels: true },
        traiter: { documents: true, courriers: true, appels: true, cheques: true },
    },
};

const COURRIERS = {
    elements: [
        {
            id: 10, famille: 'courriers', reference: 'CRE-2026-0001', objet: 'Demande de pièces', expediteur: 'Préfecture', adresse_a: 'Claire MBALLA',
            auteur: 'Sophie LEMAIRE', extension: 'pdf', recu: heuresAvant(300), heures: 300, echeance: null, en_retard: true, relances: [],
        },
        {
            id: 11, famille: 'courriers', reference: 'CRE-2026-0002', objet: 'Réponse mairie', expediteur: 'Mairie', adresse_a: 'Direction',
            auteur: 'Paul FOTSO', extension: 'pdf', recu: heuresAvant(48), heures: 48, echeance: null, en_retard: false,
            relances: [{ mode: 'automatique', par: null, le: heuresAvant(30), destinataires: 4, message: null }],
        },
    ],
    page: 1, pages: 1, total_resultats: 2, par_page: 20, compteurs: { tous: 2, retard: 1, jamais: 1, relance: 1 },
};

const APPELS = {
    elements: [
        {
            id: 1, famille: 'appels', nom: 'Mme Rossi', organisation: 'CPAM', telephone: '06 12 00 00 11', objet: 'Rappeler', message: null,
            pour: ['Sophie LEMAIRE'], oriente: null, auteur: 'Paul FOTSO', recu: heuresAvant(9), heures: 9, en_retard: true, relances: [],
        },
    ],
    page: 1, pages: 1, total_resultats: 1, par_page: 20, compteurs: { tous: 2, retard: 1, jamais: 2, relance: 0 },
};

const CHEQUES = {
    elements: [
        { id: 7, famille: 'cheques', emetteur: 'Société Dubois', beneficiaire: null, numero: '1234567', banque: 'Banque A', bordereau: 'BR-1', montant: 1240.5, auteur: 'Claire MBALLA', recu: heuresAvant(72), heures: 72, en_retard: false, relances: [] },
    ],
    page: 1, pages: 1, total_resultats: 1, par_page: 20, compteurs: { tous: 1, retard: 0, jamais: 0, relance: 0 },
};

const DOCUMENTS = {
    documents: [
        {
            id: 1, famille: 'documents', courrier: false, titre: 'Facture 114', extension: 'pdf', auteur: 'Sophie LEMAIRE', statut: 'SOUMIS', attente: true, heures: 480, jours: 20,
            echeance: null, delai_depasse: false, en_retard: true, dossier: { nom: 'Comptabilité', nom_en: null }, type: { nom: 'Factures', nom_en: null }, service: 'Comptabilité', relances: [],
        },
        {
            id: 10, famille: 'documents', courrier: true, titre: 'Courrier entrant - préfecture', extension: 'pdf', auteur: 'Sophie LEMAIRE', statut: 'SOUMIS', attente: true, heures: 300, jours: 12,
            echeance: null, delai_depasse: false, en_retard: true, dossier: { nom: 'Courriers', nom_en: null }, type: null, service: 'Administratif', relances: [],
        },
    ],
    page: 1, pages: 12, total_resultats: 230, par_page: 20,
    compteurs: { tous: 230, retard: 102, attente: 187, rejetes: 43, jamais: 180, relance: 7 },
    dossiers: [{ id: 1, nom: 'Comptabilité', nom_en: null, total: 120 }],
};

const GROUPES_COURRIER = { groupes: [
    { public: 'service', libelle: 'Service', nombre: 4, noms: ['Paul FOTSO', 'Sophie LEMAIRE'] },
    { public: 'admins', libelle: 'Admins', nombre: 2, noms: ['Anne ADMIN'] },
] };

function installerServeur() {
    traitement.getCompteursTraitement.mockImplementation(() => reponse(COMPTEURS));
    traitement.getListeTraitement.mockImplementation((famille) => reponse({ documents: DOCUMENTS, courriers: COURRIERS, appels: APPELS, cheques: CHEQUES }[famille]));
    traitement.getDestinatairesTraitement.mockImplementation(() => reponse(GROUPES_COURRIER));
    traitement.relancerTraitement.mockImplementation(({ id }) => reponse({
        message: 'Relance envoyée', destinataires: 4,
        relance: { mode: 'manuelle', par: 'Claire MBALLA', le: new Date().toISOString(), destinataires: 4, message: null, id },
    }));
    appel.marquerAppelTraite.mockImplementation(() => reponse({}));
    cheque.marquerChequeTraite.mockImplementation(() => reponse({}));
    docApi.resoudreCourrier.mockImplementation(() => reponse({}));
    docApi.transitionDocument.mockImplementation(() => reponse({}));
}

function monter(url = '/a-traiter') {
    return render(<MemoryRouter initialEntries={[url]}><ATraiter /></MemoryRouter>);
}

beforeAll(async () => { await i18n.changeLanguage('fr'); });
beforeEach(() => { jest.clearAllMocks(); installerServeur(); });

const onglet = (nom) => screen.getByRole('tab', { name: new RegExp(`^${nom}`) });

describe('page À traiter', () => {
    test('les onglets montrent le nombre et le retard de chaque famille, documents d\'abord', async () => {
        monter();
        await screen.findByText('Facture 114');
        expect(onglet('Documents')).toHaveTextContent('230');
        expect(onglet('Documents')).toHaveTextContent('102 en retard');
        expect(onglet('Courriers')).toHaveTextContent('2');
        expect(onglet('Appels')).toBeInTheDocument();
        expect(onglet('Chèques')).toHaveTextContent('1');
        expect(onglet('Documents')).toHaveAttribute('aria-selected', 'true');
    });

    test('un courrier est repéré comme tel dans l\'onglet Documents', async () => {
        monter();
        await screen.findByText('Facture 114');
        const ligne = screen.getByText('Courrier entrant - préfecture').closest('tr');
        expect(within(ligne).getByText('Courrier')).toBeInTheDocument();
        expect(within(screen.getByText('Facture 114').closest('tr')).queryByText('Courrier')).toBeNull();
    });

    test('onglet Courriers : adressé à, qui doit traiter, jamais relancé / dernière relance automatique', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Demande de pièces');
        const ligne = screen.getByText('Demande de pièces').closest('tr');
        expect(within(ligne).getByText('Claire MBALLA')).toBeInTheDocument();
        expect(within(ligne).getByText('Service administratif')).toBeInTheDocument();
        expect(within(ligne).getByText('Jamais relancé')).toBeInTheDocument();
        const autre = screen.getByText('Réponse mairie').closest('tr');
        expect(within(autre).getByTitle('Relance automatique')).toHaveTextContent('il y a 30 h'.replace('30 h', '1 j'));
    });

    test('Relancer : la fenêtre dit à qui, on décoche un groupe, l\'envoi ne part que vers les groupes cochés', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Demande de pièces');
        fireEvent.click(within(screen.getByText('Demande de pièces').closest('tr')).getByRole('button', { name: /Relancer/ }));

        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        expect(await within(fenetre).findByText('Service administratif')).toBeInTheDocument();
        expect(within(fenetre).getByText(/4 personnes · Paul FOTSO, Sophie LEMAIRE/)).toBeInTheDocument();
        expect(within(fenetre).getByText('Administrateurs')).toBeInTheDocument();

        fireEvent.click(within(fenetre).getAllByRole('checkbox')[1]); // décoche les administrateurs
        fireEvent.change(within(fenetre).getByLabelText('Message'), { target: { value: 'Avant vendredi' } });
        fireEvent.click(within(fenetre).getByRole('button', { name: /Envoyer la relance/ }));

        await waitFor(() => expect(traitement.relancerTraitement).toHaveBeenCalledTimes(1));
        expect(traitement.relancerTraitement).toHaveBeenCalledWith({ type: 'courrier', id: 10, publics: ['service'], message: 'Avant vendredi' });
        await waitFor(() => expect(toast.success).toHaveBeenCalled());
        // L'historique de la ligne se met à jour sans recharger la liste.
        await waitFor(() => expect(within(screen.getByText('Demande de pièces').closest('tr')).getByText('à l\'instant')).toBeInTheDocument());
        expect(screen.queryByRole('dialog', { name: 'Relancer' })).toBeNull();
    });

    test('Relancer : refus si aucun destinataire n\'est coché, rien n\'est envoyé', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Demande de pièces');
        fireEvent.click(within(screen.getByText('Demande de pièces').closest('tr')).getByRole('button', { name: /Relancer/ }));
        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        await within(fenetre).findByText('Service administratif');
        within(fenetre).getAllByRole('checkbox').forEach((c) => fireEvent.click(c));
        fireEvent.click(within(fenetre).getByRole('button', { name: /Envoyer la relance/ }));
        expect(await within(fenetre).findByRole('alert')).toHaveTextContent('Choisissez au moins un destinataire');
        expect(traitement.relancerTraitement).not.toHaveBeenCalled();
    });

    test('une erreur du serveur est affichée dans la fenêtre, la relance reste ouverte', async () => {
        traitement.relancerTraitement.mockImplementation(() => reponse({ error: 'Ce courrier n\'est plus en attente.' }, false));
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Demande de pièces');
        fireEvent.click(within(screen.getByText('Demande de pièces').closest('tr')).getByRole('button', { name: /Relancer/ }));
        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        await within(fenetre).findByText('Service administratif');
        fireEvent.click(within(fenetre).getByRole('button', { name: /Envoyer la relance/ }));
        expect(await within(fenetre).findByRole('alert')).toHaveTextContent('plus en attente');
    });

    test('un élément relancé il y a moins de 24 h affiche un avertissement, pas au-delà', async () => {
        const recent = { ...COURRIERS, elements: COURRIERS.elements.map((e) => (e.id === 11 ? { ...e, relances: [{ mode: 'automatique', par: null, le: heuresAvant(5), destinataires: 4, message: null }] } : e)) };
        traitement.getListeTraitement.mockImplementation((famille) => reponse(famille === 'courriers' ? recent : DOCUMENTS));
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Réponse mairie');
        fireEvent.click(within(screen.getByText('Réponse mairie').closest('tr')).getByRole('button', { name: /Relancer/ }));
        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        expect(await within(fenetre).findByText(/Déjà relancé il y a 5 h par le système/)).toBeInTheDocument();
    });

    test('relancé il y a plus de 24 h : pas d\'avertissement', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Réponse mairie');
        fireEvent.click(within(screen.getByText('Réponse mairie').closest('tr')).getByRole('button', { name: /Relancer/ }));
        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        await within(fenetre).findByText('Service administratif');
        expect(within(fenetre).queryByText(/Déjà relancé/)).toBeNull();
    });

    test('le détail s\'ouvre au clic sur la ligne : informations, qui doit traiter, historique', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        fireEvent.click((await screen.findByText('Réponse mairie')).closest('tr'));
        const volet = await screen.findByRole('dialog', { name: 'Réponse mairie' });
        expect(within(volet).getByText('Informations')).toBeInTheDocument();
        expect(within(volet).getByText('CRE-2026-0002')).toBeInTheDocument();
        expect(await within(volet).findByText('Qui doit traiter')).toBeInTheDocument();
        expect(await within(volet).findByText('Administrateurs')).toBeInTheDocument();
        expect(within(volet).getByText('Relance automatique')).toBeInTheDocument();
        expect(within(volet).getByText('Courrier enregistré')).toBeInTheDocument();
        fireEvent.click(within(volet).getByRole('button', { name: 'Fermer' }));
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Réponse mairie' })).toBeNull());
    });

    test('appels : marquer traité appelle le serveur puis recharge', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Appels/ }));
        await screen.findByText('Mme Rossi');
        // Le bouton est à côté de « Relancer », plus caché dans le menu « ⋯ ».
        fireEvent.click(within(screen.getByText('Mme Rossi').closest('tr')).getByRole('button', { name: /Marquer traité/ }));
        await waitFor(() => expect(appel.marquerAppelTraite).toHaveBeenCalledWith(1));
        await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Marqué traité'));
        await waitFor(() => expect(traitement.getListeTraitement.mock.calls.filter(([f]) => f === 'appels').length).toBeGreaterThan(1));
    });

    test('courriers : Marquer traité à côté de Relancer pose l\'état « Traité »', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Réponse mairie');
        const ligne = screen.getByText('Réponse mairie').closest('tr');
        expect(within(ligne).getByRole('button', { name: /Relancer/ })).toBeInTheDocument();
        fireEvent.click(within(ligne).getByRole('button', { name: /Marquer traité/ }));
        await waitFor(() => expect(docApi.resoudreCourrier).toHaveBeenCalledWith(11, { etat_courrier: 'Traité' }));
    });

    test('documents : Marquer traité demande confirmation avant de valider', async () => {
        monter();
        const ligne = (await screen.findByText('Facture 114')).closest('tr');
        const confirmer = jest.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
        fireEvent.click(within(ligne).getByRole('button', { name: /Marquer traité/ }));
        expect(docApi.transitionDocument).not.toHaveBeenCalled();
        fireEvent.click(within(ligne).getByRole('button', { name: /Marquer traité/ }));
        await waitFor(() => expect(docApi.transitionDocument).toHaveBeenCalledWith(1, { nouveau_statut: 'VALIDE_ET_TRAITE' }));
        confirmer.mockRestore();
    });

    test('chèques : pas de relance, un bouton Marquer traité', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Chèques/ }));
        await screen.findByText('Société Dubois');
        const ligne = screen.getByText('Société Dubois').closest('tr');
        expect(within(ligne).queryByRole('button', { name: /Relancer/ })).toBeNull();
        fireEvent.click(within(ligne).getByRole('button', { name: /Marquer traité/ }));
        await waitFor(() => expect(cheque.marquerChequeTraite).toHaveBeenCalledWith(7));
    });

    test('sélection multiple : la barre d\'actions relance chaque élément sans choix de destinataires', async () => {
        monter();
        fireEvent.click(await screen.findByRole('tab', { name: /^Courriers/ }));
        await screen.findByText('Demande de pièces');
        screen.getAllByRole('checkbox', { name: 'Sélectionner' }).forEach((c) => fireEvent.click(c));
        expect(await screen.findByText('2 sélectionnés')).toBeInTheDocument();
        const barre = screen.getByText('2 sélectionnés').parentElement;
        fireEvent.click(within(barre).getByRole('button', { name: /Relancer/ }));
        const fenetre = await screen.findByRole('dialog', { name: 'Relancer' });
        expect(within(fenetre).getByText('Relancer 2 éléments')).toBeInTheDocument();
        expect(traitement.getDestinatairesTraitement).not.toHaveBeenCalled();
        fireEvent.click(within(fenetre).getByRole('button', { name: /Envoyer la relance/ }));
        await waitFor(() => expect(traitement.relancerTraitement).toHaveBeenCalledTimes(2));
        expect(traitement.relancerTraitement).toHaveBeenCalledWith({ type: 'courrier', id: 10, publics: [], message: '' });
        await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Relance envoyée pour 2 éléments'));
        await waitFor(() => expect(screen.queryByText('2 sélectionnés')).toBeNull());
    });

    test('le filtre et le tri partent au serveur, la recherche attend la fin de la frappe', async () => {
        monter();
        await screen.findByText('Facture 114');
        fireEvent.click(screen.getByRole('button', { name: /Toutes les situations/ }));
        fireEvent.click(await screen.findByText(/^En retard \(102\)$/));
        await waitFor(() => expect(traitement.getListeTraitement).toHaveBeenLastCalledWith('documents', expect.objectContaining({ filtre: 'retard' })));
        fireEvent.click(screen.getByRole('button', { name: /^Document/ }));
        await waitFor(() => expect(traitement.getListeTraitement).toHaveBeenLastCalledWith('documents', expect.objectContaining({ tri: 'titre', sens: 'asc' })));
        const avant = traitement.getListeTraitement.mock.calls.length;
        fireEvent.change(screen.getByPlaceholderText('Rechercher'), { target: { value: 'fact' } });
        expect(traitement.getListeTraitement.mock.calls.length).toBe(avant);
        await waitFor(() => expect(traitement.getListeTraitement).toHaveBeenLastCalledWith('documents', expect.objectContaining({ q: 'fact' })), { timeout: 2000 });
    });

    test('sans le droit « appels », l\'onglet Appels n\'existe pas', async () => {
        traitement.getCompteursTraitement.mockImplementation(() => reponse({
            familles: { ...COMPTEURS.familles, appels: null },
            droits: { ...COMPTEURS.droits, familles: { ...COMPTEURS.droits.familles, appels: false }, relancer: { documents: false, courriers: false, appels: false }, traiter: { appels: false, cheques: false } },
        }));
        monter();
        await screen.findByText('Facture 114');
        await waitFor(() => expect(screen.queryByRole('tab', { name: /^Appels/ })).toBeNull());
        // Et aucun bouton de relance sans le droit.
        expect(screen.queryAllByRole('button', { name: /Relancer/ })).toHaveLength(0);
    });

    test('liste vide : message « Tout est à jour »', async () => {
        traitement.getListeTraitement.mockImplementation(() => reponse({ elements: [], page: 1, pages: 1, total_resultats: 0, par_page: 20, compteurs: { tous: 0, retard: 0, jamais: 0, relance: 0 } }));
        monter('/a-traiter?famille=courriers');
        expect(await screen.findByText('Tout est à jour')).toBeInTheDocument();
        expect(screen.getByText('Aucun courrier en attente.')).toBeInTheDocument();
    });

    test('sur téléphone : des cartes à la place du tableau, avec Relancer et le tri', async () => {
        const avant = window.matchMedia;
        window.matchMedia = (q) => ({ matches: true, media: q, addEventListener: () => {}, removeEventListener: () => {}, addListener: () => {}, removeListener: () => {} });
        try {
            monter();
            await screen.findByText('Facture 114');
            expect(document.querySelector('table')).toBeNull();
            expect(screen.getAllByRole('button', { name: /Relancer/ }).length).toBeGreaterThan(0);
            expect(screen.getAllByText('Depuis').length).toBeGreaterThan(0);
        } finally {
            window.matchMedia = avant;
        }
    });

    test('erreur de chargement : message et bouton Réessayer', async () => {
        traitement.getListeTraitement.mockImplementation(() => Promise.reject(new Error('réseau')));
        monter();
        expect(await screen.findByText('Impossible de charger la liste.')).toBeInTheDocument();
        traitement.getListeTraitement.mockImplementation(() => reponse(DOCUMENTS));
        fireEvent.click(screen.getByRole('button', { name: /Réessayer/ }));
        expect(await screen.findByText('Facture 114')).toBeInTheDocument();
    });
});
