import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import MenuDeroulant from './MenuDeroulant';
import { usePermissions } from '../hooks/usePermissions';
import { changerEspaceConnecte, chargerEspaces, lireEspace } from '../utils/espace';

/**
 * Le Super Administrateur passe d'un espace (HisDocs, Perstidoc, AG Doc) à
 * l'autre sans se reconnecter. Réservé à ce rôle : tout autre compte
 * appartient à un seul espace et ne voit pas ce menu.
 */
function SelecteurEspace() {
    const { t } = useTranslation();
    const { isSuperAdministrator } = usePermissions();
    const [espaces, setEspaces] = useState([]);

    useEffect(() => {
        if (!isSuperAdministrator) return undefined;
        let annule = false;
        chargerEspaces().then((liste) => { if (!annule && liste) setEspaces(liste); });
        return () => { annule = true; };
    }, [isSuperAdministrator]);

    if (!isSuperAdministrator || espaces.length < 2) return null;
    const courant = lireEspace() || espaces[0].code;

    return (
        <MenuDeroulant
            value={courant}
            options={espaces.map((e) => ({ value: e.code, label: e.nom }))}
            onChange={async (code) => {
                if (code === courant) return;
                try { await changerEspaceConnecte(code); } catch { toast.error(t('espaces.erreurChangement')); }
            }}
            className='hidden sm:block'
            boutonClassName='h-10 rounded-[10px] bg-card text-[13px] font-medium'
        />
    );
}

export default SelecteurEspace;
