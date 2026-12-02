import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'react-toastify';
import { usePermissions } from '../hooks/usePermissions';
import { changerEspaceConnecte, chargerEspaces, lireEspace } from '../utils/espace';
import hisLogo from '../assets/his-badge.png';

/**
 * Le Super Administrateur passe d'un espace (HisDocs, Perstidoc, AG Doc) à
 * l'autre en cliquant sur son logo, sans se reconnecter. L'espace ouvert a un
 * anneau de sa couleur ; les autres sont estompés. Réservé à ce rôle : tout
 * autre compte appartient à un seul espace et ne voit pas ces logos.
 */
function SelecteurEspace() {
    const { t } = useTranslation();
    const { isSuperAdministrator } = usePermissions();
    const [espaces, setEspaces] = useState([]);
    const [enCours, setEnCours] = useState(false);

    useEffect(() => {
        if (!isSuperAdministrator) return undefined;
        let annule = false;
        chargerEspaces().then((liste) => { if (!annule && liste) setEspaces(liste); });
        return () => { annule = true; };
    }, [isSuperAdministrator]);

    if (!isSuperAdministrator || espaces.length < 2) return null;
    const courant = lireEspace() || espaces[0].code;

    const aller = async (code) => {
        if (code === courant || enCours) return;
        setEnCours(true);
        try { await changerEspaceConnecte(code); } catch { toast.error(t('espaces.erreurChangement')); setEnCours(false); }
    };

    return (
        <div role='group' aria-label={t('espaces.menu')} className='flex items-start gap-3'>
            {espaces.map((e) => {
                const actif = e.code === courant;
                return (
                    <button
                        key={e.code}
                        type='button'
                        onClick={() => aller(e.code)}
                        aria-pressed={actif}
                        aria-label={e.nom}
                        title={e.nom}
                        disabled={enCours}
                        className={`flex flex-col items-center gap-0.5 rounded-lg px-1 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/50 ${actif ? '' : 'opacity-50 hover:opacity-100'}`}
                    >
                        <span
                            className='h-8 w-8 rounded-full bg-white'
                            style={actif ? { boxShadow: `0 0 0 2.5px ${e.couleur}` } : undefined}
                        >
                            <img src={hisLogo} alt='' className='h-full w-full rounded-full object-cover' />
                        </span>
                        <span className={`hidden text-[10px] leading-none sm:block ${actif ? 'font-semibold' : 'font-medium'}`} style={actif ? { color: e.couleur } : undefined}>{e.nom}</span>
                    </button>
                );
            })}
        </div>
    );
}

export default SelecteurEspace;
