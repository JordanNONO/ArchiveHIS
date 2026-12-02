import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { LuLoader2 } from 'react-icons/lu';
import { chargerEspaces, choisirEspace } from '../utils/espace';
import hisLogo from '../assets/his-badge.png';

/**
 * Première chose vue en ouvrant le site : quel espace ouvrir (HisDocs,
 * Perstidoc, AG Doc). Chaque espace est une application complète, avec ses
 * propres comptes et ses propres documents ; le choix est retenu dans ce
 * navigateur (voir utils/espace.js).
 *
 * `onChoisi(code)` : l'espace est retenu. `onIgnorer()` : le serveur ne propose
 * qu'un espace ou ne répond pas — on affiche la connexion habituelle.
 */

const fonce = (hex) => {
    const m = /^#([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return '#14284a';
    const n = parseInt(m[1], 16);
    const c = (v) => Math.max(0, Math.round(v * 0.72)).toString(16).padStart(2, '0');
    return `#${c(n >> 16)}${c((n >> 8) & 255)}${c(n & 255)}`;
};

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

    if (!espaces) {
        return (
            <div className='flex min-h-screen w-full items-center justify-center bg-gradient-to-b from-[#1B365D] to-[#0A0F16]'>
                <LuLoader2 size={26} className='animate-spin text-white/60' aria-label={t('commun.chargement')} />
            </div>
        );
    }

    return (
        <div className='flex min-h-screen w-full flex-col items-center justify-center bg-gradient-to-b from-[#1B365D] to-[#0A0F16] px-5 py-12'>
            <h1 className='text-center text-2xl font-semibold tracking-wide text-white sm:text-3xl' style={{ fontFamily: 'Georgia, serif' }}>{t('espaces.titre')}</h1>
            <p className='mb-9 mt-2 max-w-md text-center text-sm text-white/60'>{t('espaces.sousTitre')}</p>
            <div className='grid w-full max-w-3xl grid-cols-1 gap-4 sm:grid-cols-3'>
                {espaces.map((e) => (
                    <button
                        key={e.code}
                        type='button'
                        onClick={() => { choisirEspace(e.code); onChoisi(e.code); }}
                        style={{ '--c': e.couleur }}
                        className='group flex flex-col items-center gap-3 rounded-2xl border border-white/15 bg-white/5 px-4 py-6 text-white transition hover:-translate-y-0.5 hover:border-[var(--c)] hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60'
                    >
                        {e.code === 'his' ? (
                            <span className='h-[74px] w-[74px] rounded-full bg-white ring-4 ring-white/10'>
                                <img src={hisLogo} alt='' className='h-full w-full rounded-full object-cover' />
                            </span>
                        ) : (
                            <span
                                aria-hidden='true'
                                className='flex h-[74px] w-[74px] items-center justify-center rounded-full text-3xl italic text-white ring-4 ring-white/10'
                                style={{ fontFamily: 'Georgia, serif', fontWeight: 600, background: `linear-gradient(135deg, ${e.couleur}, ${fonce(e.couleur)})` }}
                            >{e.sigle}</span>
                        )}
                        <span className='text-lg font-semibold' style={{ fontFamily: 'Georgia, serif' }}>{e.nom}</span>
                        {e.sous_titre && <span className='text-xs text-white/55'>{e.sous_titre}</span>}
                    </button>
                ))}
            </div>
        </div>
    );
}

export default ChoixEspace;
