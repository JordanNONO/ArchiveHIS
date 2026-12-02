import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { LuChevronRight } from 'react-icons/lu';
import { chargerEspaces, choisirEspace } from '../utils/espace';
import hisLogo from '../assets/his-badge.png';
import LanguageSwitcher from './LanguageSwitcher';
import { EnTeteMobileHis, PanneauMarqueHis } from './MarqueHis';

/**
 * Première chose vue en ouvrant le site : quelle application ouvrir (HisDocs,
 * Perstidoc, AG Doc). Même mise en page que la connexion qui suit (identité HIS
 * à gauche, action à droite), pour que les deux étapes s'enchaînent sans saut.
 * Chaque application est complète, avec ses propres comptes et documents ; le
 * choix vaut pour cet onglet (voir utils/espace.js).
 *
 * `onChoisi(code)` : l'espace est retenu. `onIgnorer()` : le serveur ne propose
 * qu'un espace ou ne répond pas — on affiche la connexion habituelle.
 */

function ChoixEspace({ onChoisi, onIgnorer }) {
    const { t } = useTranslation();
    const [espaces, setEspaces] = useState(null);

    useEffect(() => {
        let annule = false;
        chargerEspaces().then((liste) => {
            if (annule) return;
            if (!liste || liste.length < 2) { onIgnorer(); return; }
            setEspaces(liste);
        });
        return () => { annule = true; };
    }, [onIgnorer]);

    return (
        <div className='min-h-screen w-full flex flex-col lg:flex-row bg-background relative'>
            <div className='absolute top-4 right-4 z-10'>
                <LanguageSwitcher variant='light' />
            </div>
            <PanneauMarqueHis />

            <div className='flex flex-1 items-center justify-center px-5 py-10 sm:px-8'>
                <div className='w-full max-w-sm'>
                    <EnTeteMobileHis />

                    <h2 className='text-2xl font-semibold text-foreground'>{t('espaces.titre')}</h2>
                    <p className='text-sm text-muted-foreground mt-1.5 mb-8'>{t('espaces.sousTitre')}</p>

                    {!espaces ? (
                        <div className='space-y-3' role='status' aria-label={t('commun.chargement')}>
                            {[0, 1, 2].map((i) => (
                                <div key={i} className='h-[66px] rounded-xl border border-border bg-muted/40 animate-pulse' />
                            ))}
                        </div>
                    ) : (
                        <ul className='space-y-3'>
                            {espaces.map((e) => (
                                <li key={e.code}>
                                    <button
                                        type='button'
                                        onClick={() => { choisirEspace(e.code, e.nom); onChoisi(e.code); }}
                                        className='group flex w-full items-center gap-3.5 rounded-xl border border-border bg-card px-4 py-3 text-left transition-colors hover:border-primary/40 hover:bg-muted/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/30'
                                    >
                                        <img src={hisLogo} alt='' className='h-10 w-10 shrink-0 rounded-full object-cover ring-1 ring-border' />
                                        <span className='flex-1 text-base font-semibold text-foreground'>{e.nom}</span>
                                        <LuChevronRight size={18} aria-hidden='true' className='shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5 group-hover:text-primary' />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </div>
    );
}

export default ChoixEspace;
