import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import ChoixEspace from './ChoixEspace';
import * as espace from '../utils/espace';
import i18n from '../i18n';

jest.mock('../assets/his-badge.png', () => 'his.png');

const ESPACES = [
    { id: 1, code: 'his', nom: 'HisDocs', sous_titre: 'Hetep Iaout Services', sigle: 'HIS', couleur: '#2B7BC4' },
    { id: 2, code: 'perstidoc', nom: 'Perstidoc', sous_titre: 'Espace Perstidoc', sigle: 'PER', couleur: '#1F8A77' },
    { id: 3, code: 'agdoc', nom: 'AG Doc', sous_titre: 'Espace AG Doc', sigle: 'AG', couleur: '#C47F1E' },
];

describe('choix de l\'espace', () => {
    beforeAll(async () => { await i18n.changeLanguage('fr'); });
    afterEach(() => { jest.restoreAllMocks(); localStorage.clear(); });

    test('les trois espaces sont proposés ; un clic retient le choix', async () => {
        jest.spyOn(espace, 'chargerEspaces').mockResolvedValue(ESPACES);
        const onChoisi = jest.fn();
        render(<ChoixEspace onChoisi={onChoisi} onIgnorer={jest.fn()} />);
        expect(screen.getByText('Choisissez votre espace')).toBeInTheDocument();
        expect(screen.getByRole('status')).toBeInTheDocument();
        expect(await screen.findByText('HisDocs')).toBeInTheDocument();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        expect(screen.getByText('Perstidoc')).toBeInTheDocument();
        fireEvent.click(screen.getByText('AG Doc'));
        expect(onChoisi).toHaveBeenCalledWith('agdoc');
        expect(espace.lireEspace()).toBe('agdoc');
    });

    test('un seul espace, ou un serveur muet : on passe directement à la connexion habituelle', async () => {
        jest.spyOn(espace, 'chargerEspaces').mockResolvedValue(null);
        const onIgnorer = jest.fn();
        render(<ChoixEspace onChoisi={jest.fn()} onIgnorer={onIgnorer} />);
        await waitFor(() => expect(onIgnorer).toHaveBeenCalled());
    });
});
