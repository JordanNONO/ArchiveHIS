import {
    accesDe, aLaPartie, peutGererPartie, aUnePartieATraiter, partieDuChemin, cheminAutorise,
    modulesVersPayload, payloadVersModules, niveauParDefaut, PARTIES, PARTIE_DU_LIEN,
} from './acces';

const complet = { limite: false, modules: {} };
const chequesSeuls = { limite: true, modules: { cheques: 'gerer' } };
const lecture = { limite: true, modules: { cheques: 'consulter', documents: 'consulter' } };
const rien = { limite: true, modules: {} };

describe('accès par partie', () => {
    test('un compte à accès complet a tout et peut tout gérer', () => {
        expect(aLaPartie(complet, 'documents')).toBe(true);
        expect(peutGererPartie(complet, 'cheques')).toBe(true);
        expect(cheminAutorise(complet, '/bulletins-paie')).toBe(true);
        expect(aUnePartieATraiter(complet)).toBe(true);
    });

    test('un compte sans information d\'accès (ancienne session) est traité comme complet', () => {
        expect(accesDe({})).toEqual({ limite: false, modules: {} });
        expect(accesDe(undefined)).toEqual({ limite: false, modules: {} });
        expect(aLaPartie(accesDe({}), 'documents')).toBe(true);
    });

    test('« chèques seulement » : les chèques s\'ouvrent et se gèrent, le reste est fermé', () => {
        expect(aLaPartie(chequesSeuls, 'cheques')).toBe(true);
        expect(peutGererPartie(chequesSeuls, 'cheques')).toBe(true);
        for (const p of ['documents', 'appels', 'telephonie', 'personnel', 'fluctuation', 'pai', 'activite', 'stats']) {
            expect(aLaPartie(chequesSeuls, p)).toBe(false);
        }
    });

    test('consulter n\'est pas gérer', () => {
        expect(aLaPartie(lecture, 'cheques')).toBe(true);
        expect(peutGererPartie(lecture, 'cheques')).toBe(false);
    });

    test('le tableau de bord et le profil sont toujours ouverts, même sans aucune partie', () => {
        expect(aLaPartie(rien, 'toujours')).toBe(true);
        expect(cheminAutorise(rien, '/')).toBe(true);
        expect(cheminAutorise(rien, '/profile')).toBe(true);
        expect(cheminAutorise(rien, '/cheques')).toBe(false);
    });

    test('la page À traiter s\'ouvre dès qu\'on a documents, appels ou chèques', () => {
        expect(aUnePartieATraiter(chequesSeuls)).toBe(true);
        expect(aUnePartieATraiter({ limite: true, modules: { appels: 'gerer' } })).toBe(true);
        expect(aUnePartieATraiter({ limite: true, modules: { pai: 'consulter' } })).toBe(false);
        expect(aUnePartieATraiter(rien)).toBe(false);
        expect(cheminAutorise(chequesSeuls, '/a-traiter')).toBe(true);
        expect(cheminAutorise({ limite: true, modules: { pai: 'consulter' } }, '/a-traiter')).toBe(false);
    });

    test('chaque page appartient à la bonne partie', () => {
        const attendu = {
            '/courriers': 'documents', '/doc': 'documents', '/folder/12': 'documents', '/view/5/pdf': 'documents', '/corbeille': 'documents',
            '/appels': 'appels', '/cheques': 'cheques', '/telephonie': 'telephonie', '/personnel': 'personnel',
            '/fluctuation-rh': 'fluctuation', '/pai/3/protocole': 'pai', '/activite': 'activite', '/statistiques': 'stats',
            '/a-traiter?famille=cheques': 'atraiter', '/': 'toujours', '/profile': 'toujours', '/formation': 'toujours',
        };
        Object.entries(attendu).forEach(([chemin, partie]) => expect(partieDuChemin(chemin)).toBe(partie));
    });

    test('l\'administration et les bulletins de paie ne sont jamais ouverts à un compte limité', () => {
        for (const chemin of ['/setting', '/bulletins-paie', '/mes-bulletins', '/inconnue']) {
            expect(partieDuChemin(chemin)).toBeNull();
            expect(cheminAutorise({ limite: true, modules: { documents: 'gerer', cheques: 'gerer' } }, chemin)).toBe(false);
        }
    });

    test('un préfixe n\'attrape pas un mot voisin', () => {
        expect(partieDuChemin('/chequesX')).toBeNull();
        expect(partieDuChemin('/documentation')).toBeNull();
    });

    test('le menu : un lien du menu appartient à une partie du catalogue', () => {
        const ids = PARTIES.map((p) => p.id);
        Object.entries(PARTIE_DU_LIEN).forEach(([, partie]) => {
            if (partie && partie !== 'toujours') expect(ids).toContain(partie);
        });
        expect(PARTIE_DU_LIEN['bulletins-paie']).toBeNull();
    });

    test('conversion vers et depuis ce que le serveur attend', () => {
        expect(modulesVersPayload({ cheques: 'gerer', documents: 'consulter' })).toEqual([{ module: 'cheques', niveau: 'gerer' }, { module: 'documents', niveau: 'consulter' }]);
        expect(payloadVersModules([{ module: 'cheques', niveau: 'gerer' }])).toEqual({ cheques: 'gerer' });
        expect(payloadVersModules(undefined)).toEqual({});
    });

    test('niveau proposé à la case : consulter s\'il existe, sinon le seul niveau (appels : gérer)', () => {
        expect(niveauParDefaut('cheques')).toBe('consulter');
        expect(niveauParDefaut('appels')).toBe('gerer');
        expect(niveauParDefaut('stats')).toBe('consulter');
    });
});
