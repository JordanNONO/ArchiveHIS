import React from 'react';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import SelecteurEspace from './SelecteurEspace';
import * as espace from '../utils/espace';

jest.mock('react-i18next', () => ({ useTranslation: () => ({ t: (k) => k }) }));
jest.mock('react-toastify', () => ({ toast: { error: jest.fn() } }));
jest.mock('../assets/his-badge.png', () => 'his.png');
jest.mock('../hooks/usePermissions', () => ({ usePermissions: jest.fn() }));
jest.mock('../utils/espace');

const { usePermissions } = require('../hooks/usePermissions');
const liste = [
    { code: 'his', nom: 'HisDocs', couleur: '#2B7BC4' },
    { code: 'perstidoc', nom: 'Prestidocs', couleur: '#1F8A77' },
    { code: 'agdoc', nom: 'AGDocs', couleur: '#C47F1E' },
];

beforeEach(() => {
    espace.chargerEspaces.mockResolvedValue(liste);
    espace.lireEspace.mockReturnValue('his');
    espace.changerEspaceConnecte.mockResolvedValue();
});

test('un Super Administrateur voit les trois logos et change d\'espace en cliquant', async () => {
    usePermissions.mockReturnValue({ isSuperAdministrator: true });
    render(<SelecteurEspace />);
    const perstidoc = await screen.findByRole('button', { name: 'Prestidocs' });
    expect(screen.getAllByRole('button')).toHaveLength(3);
    expect(screen.getByRole('button', { name: 'HisDocs' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(perstidoc);
    await waitFor(() => expect(espace.changerEspaceConnecte).toHaveBeenCalledWith('perstidoc'));
});

test('cliquer sur l\'espace ouvert ne fait rien', async () => {
    usePermissions.mockReturnValue({ isSuperAdministrator: true });
    render(<SelecteurEspace />);
    fireEvent.click(await screen.findByRole('button', { name: 'HisDocs' }));
    expect(espace.changerEspaceConnecte).not.toHaveBeenCalled();
});

test('un autre rôle ne voit rien', () => {
    usePermissions.mockReturnValue({ isSuperAdministrator: false });
    const { container } = render(<SelecteurEspace />);
    expect(container).toBeEmptyDOMElement();
});
