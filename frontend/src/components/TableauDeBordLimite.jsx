import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { LuArrowRight } from 'react-icons/lu';
import { getCompteursTraitement } from '../api/routes/traitement';
import { GROUPES_NAVIGATION } from '../constants/navigation';
import { PARTIES, aUnePartieATraiter } from '../utils/acces';

/**
 * Tableau de bord d'un compte à accès limité : une tuile par partie qui lui
 * est accordée, avec ce qui attend dans cette partie quand il y a un chiffre
 * (chèques à enregistrer, appels à traiter...). Rien d'autre : ni dossiers, ni
 * statistiques globales, ni documents hors de ses parties.
 */

/** Les liens du menu que chaque partie ouvre — « Documents et courriers » en ouvre deux. */
const LIENS_DE_LA_PARTIE = {
    activite: ['activite'],
    stats: ['statistiques'],
    appels: ['appels'],
    cheques: ['cheques'],
    telephonie: ['telephonie'],
    personnel: ['personnel'],
    fluctuation: ['fluctuation-rh'],
    pai: ['pai'],
    documents: ['documents', 'courriers'],
};

/** Quelle famille de /traitement/compteurs donne le chiffre de la tuile. */
const FAMILLE_DU_LIEN = { documents: 'documents', courriers: 'courriers', appels: 'appels', cheques: 'cheques' };

const TOUS_LES_LIENS = GROUPES_NAVIGATION.flatMap((g) => g.liens);

function TableauDeBordLimite({ acces }) {
    const { t } = useTranslation();
    const [familles, setFamilles] = useState(null);
    const user = JSON.parse(sessionStorage.getItem('user') || '{}');
    const prenom = user?.personnel?.prenom || '';

    useEffect(() => {
        let annule = false;
        getCompteursTraitement()
            .then(async (res) => { if (res.ok && !annule) setFamilles((await res.json()).familles); })
            .catch(() => { /* les tuiles s'affichent sans chiffre */ });
        return () => { annule = true; };
    }, []);

    const tuiles = PARTIES
        .filter((p) => acces.modules[p.id])
        .flatMap((p) => LIENS_DE_LA_PARTIE[p.id].map((idLien) => ({ partie: p, lien: TOUS_LES_LIENS.find((l) => l.id === idLien) })))
        .filter((x) => x.lien);

    return (
        <div className='mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-8 sm:px-6'>
            <header>
                <h1 className='text-2xl font-semibold tracking-tight text-foreground'>{prenom ? t('tableauLimite.titre', { prenom }) : t('tableauLimite.titreSansNom')}</h1>
                <p className='mt-1 text-sm text-muted-foreground'>{t('tableauLimite.sousTitre')}</p>
            </header>

            {tuiles.length === 0 ? (
                <p className='rounded-xl border border-border bg-card px-5 py-10 text-center text-sm text-muted-foreground'>{t('tableauLimite.aucunePartie')}</p>
            ) : (
                <div className={`grid gap-4 ${tuiles.length === 1 ? 'max-w-md grid-cols-1' : 'grid-cols-1 sm:grid-cols-2 lg:grid-cols-3'}`}>
                    {tuiles.map(({ lien }) => {
                        const famille = FAMILLE_DU_LIEN[lien.id] && familles?.[FAMILLE_DU_LIEN[lien.id]];
                        const Icone = lien.icon;
                        return (
                            <Link
                                key={lien.id}
                                to={lien.to}
                                className='group flex flex-col gap-4 rounded-xl border border-border bg-card p-5 transition-colors hover:border-primary/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40'
                            >
                                <span className='flex items-center justify-between'>
                                    <span className='flex h-10 w-10 items-center justify-center rounded-xl bg-primary/10 text-primary'><Icone size={19} /></span>
                                    <LuArrowRight size={17} className='text-muted-foreground transition-transform group-hover:translate-x-0.5' aria-hidden='true' />
                                </span>
                                <span>
                                    <span className='block text-[15px] font-semibold text-foreground'>{t(lien.labelKey)}</span>
                                    {famille ? (
                                        <span className='mt-1 flex flex-wrap items-baseline gap-x-2'>
                                            <span className='text-3xl font-bold leading-none tabular-nums text-foreground'>{famille.total}</span>
                                            <span className='text-sm text-muted-foreground'>{t(`tableauLimite.legende_${lien.id}`)}</span>
                                            {famille.retard > 0 && <span className='text-xs font-semibold text-red-600 dark:text-red-400'>{t('tableauLimite.enRetard', { count: famille.retard })}</span>}
                                        </span>
                                    ) : (
                                        <span className='mt-1 block text-sm text-muted-foreground'>{t('tableauLimite.ouvrir')}</span>
                                    )}
                                </span>
                            </Link>
                        );
                    })}
                </div>
            )}

            {aUnePartieATraiter(acces) && (
                <Link to='/a-traiter' className='inline-flex w-fit items-center gap-1.5 text-sm font-medium text-primary hover:underline'>
                    {t('tableauLimite.toutATraiter')} <LuArrowRight size={15} aria-hidden='true' />
                </Link>
            )}
        </div>
    );
}

export default TableauDeBordLimite;
