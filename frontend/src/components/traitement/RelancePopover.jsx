import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { messageErreur } from '../../utils/erreurs';
import { useTranslation } from 'react-i18next';
import { LuBell, LuLoader2 } from 'react-icons/lu';
import { getDestinatairesTraitement, relancerTraitement } from '../../api/routes/traitement';
import { heuresDepuis, ilYa, initiales, titreElement, TYPE_RELANCE } from '../../utils/traitement';

/**
 * « Relancer » : dit À QUI part la relance avant de l'envoyer.
 *
 * Un élément : un groupe de personnes par public prévu par la règle de
 * destinataires (config/notifications_destinataires.php), une case chacun,
 * tous cochés ; un mot facultatif. Plusieurs éléments (sélection) : chacun est
 * relancé auprès de ses destinataires habituels, sans choix à faire.
 *
 * L'appelant reçoit `onTermine([{ id, relance } | { id, erreur }])` et met sa
 * liste à jour.
 */

const LARGEUR = 340;

function Popover({ ancre, famille, elements, onFermer, onTermine }) {
    const { t } = useTranslation();
    const un = elements.length === 1;
    const element = elements[0];
    const type = TYPE_RELANCE[famille];

    const [groupes, setGroupes] = useState(un ? null : []);
    const [coches, setCoches] = useState({});
    const [message, setMessage] = useState('');
    const [envoi, setEnvoi] = useState(false);
    const [erreur, setErreur] = useState('');
    const [position, setPosition] = useState(null);
    const panneauRef = useRef(null);

    // À qui partirait la relance (un seul élément).
    useEffect(() => {
        if (!un) return undefined;
        let annule = false;
        getDestinatairesTraitement(type, element.id)
            .then(async (res) => {
                const corps = await res.json().catch(() => ({}));
                if (annule) return;
                if (!res.ok) { setErreur(await messageErreur(res, corps)); setGroupes([]); return; }
                setGroupes(corps.groupes || []);
                setCoches(Object.fromEntries((corps.groupes || []).map((g) => [g.public, true])));
            })
            .catch(async (erreur) => { const message = await messageErreur(erreur); if (!annule) { setErreur(message); setGroupes([]); } });
        return () => { annule = true; };
    }, [un, type, element.id, t]);

    // Placé sous le bouton, ou au-dessus s'il n'y a pas la place ; recalculé quand le contenu change de taille.
    useLayoutEffect(() => {
        if (!ancre || !panneauRef.current) return;
        const r = ancre.getBoundingClientRect();
        const hauteur = panneauRef.current.offsetHeight;
        const gauche = Math.min(Math.max(12, r.right - LARGEUR), window.innerWidth - LARGEUR - 12);
        const dessous = r.bottom + 6;
        setPosition({ left: gauche, top: dessous + hauteur > window.innerHeight ? Math.max(12, r.top - 6 - hauteur) : dessous });
    }, [ancre, groupes, erreur]);

    useEffect(() => {
        const surClic = (e) => {
            if (!panneauRef.current?.contains(e.target) && !ancre?.contains(e.target)) onFermer();
        };
        const surTouche = (e) => {
            if (e.key === 'Escape') { e.stopPropagation(); onFermer(); }
        };
        document.addEventListener('mousedown', surClic);
        document.addEventListener('keydown', surTouche, true);
        window.addEventListener('resize', onFermer);
        return () => {
            document.removeEventListener('mousedown', surClic);
            document.removeEventListener('keydown', surTouche, true);
            window.removeEventListener('resize', onFermer);
        };
    }, [ancre, onFermer]);

    useEffect(() => { panneauRef.current?.querySelector('input, textarea')?.focus(); }, [groupes]);

    const recente = un && element.relances?.[0] ? heuresDepuis(element.relances[0].le) : null;
    const publicsChoisis = (groupes || []).filter((g) => coches[g.public]).map((g) => g.public);

    async function envoyer() {
        setErreur('');
        if (un && publicsChoisis.length === 0) { setErreur(t('aTraiter.pasDeDestinataire')); return; }
        setEnvoi(true);

        const resultats = [];
        for (const e of elements) {
            // Sélection : pas de choix, la règle complète ; un seul élément : les groupes cochés et le mot.
            // eslint-disable-next-line no-await-in-loop
            const res = await relancerTraitement({ type, id: e.id, publics: un ? publicsChoisis : [], message: un ? message : '' }).catch(() => null);
            // eslint-disable-next-line no-await-in-loop
            const corps = res ? await res.json().catch(() => ({})) : {};
            // eslint-disable-next-line no-await-in-loop
            const erreur = res?.ok ? null : await messageErreur(res, corps);
            resultats.push(res?.ok ? { id: e.id, relance: corps.relance, destinataires: corps.destinataires } : { id: e.id, erreur });
        }
        setEnvoi(false);

        if (un && resultats[0].erreur) { setErreur(resultats[0].erreur); return; }
        onTermine(resultats);
    }

    return createPortal(
        <div
            ref={panneauRef}
            role='dialog'
            aria-label={t('aTraiter.relancer')}
            style={{ position: 'fixed', left: position?.left ?? -9999, top: position?.top ?? -9999, width: LARGEUR, maxWidth: 'calc(100vw - 24px)' }}
            className='z-[90] rounded-xl border border-border bg-card p-4 shadow-xl'
        >
            <h3 className='text-[15px] font-semibold text-foreground'>{un ? t('aTraiter.relancer') : t('aTraiter.relancerGroupe', { count: elements.length })}</h3>
            <p className='mb-3 mt-0.5 truncate text-[13px] text-muted-foreground'>{un ? titreElement(element) : t('aTraiter.relancerGroupeAide')}</p>

            {un && (groupes === null ? (
                <p className='flex items-center gap-2 py-3 text-[13px] text-muted-foreground'><LuLoader2 size={14} className='animate-spin' /> {t('aTraiter.chargementDestinataires')}</p>
            ) : groupes.length === 0 ? (
                !erreur && <p className='py-3 text-[13px] text-muted-foreground'>{t('aTraiter.aucunDestinataire')}</p>
            ) : (
                <div className='mb-3 flex flex-col gap-0.5'>
                    {groupes.map((g) => (
                        <label key={g.public} className='flex cursor-pointer items-center gap-2.5 rounded-lg p-2 hover:bg-muted/60'>
                            <input
                                type='checkbox'
                                checked={!!coches[g.public]}
                                onChange={(e) => setCoches((c) => ({ ...c, [g.public]: e.target.checked }))}
                                className='h-4 w-4 accent-primary'
                            />
                            <span className='flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[11px] font-bold text-primary' aria-hidden='true'>
                                {g.nombre > 1 ? '··' : initiales(g.noms?.[0])}
                            </span>
                            <span className='min-w-0 flex-1'>
                                <span className='block text-sm font-medium text-foreground'>{t(`aTraiter.public_${g.public}`)}</span>
                                <span className='block truncate text-[12.5px] text-muted-foreground'>
                                    {t('aTraiter.groupeNombre', { count: g.nombre })}{g.noms?.length ? ` · ${g.noms.join(', ')}` : ''}
                                </span>
                            </span>
                        </label>
                    ))}
                </div>
            ))}

            {un && (
                <textarea
                    value={message}
                    onChange={(e) => setMessage(e.target.value)}
                    maxLength={500}
                    rows={2}
                    aria-label={t('aTraiter.messageLibelle')}
                    placeholder={t('aTraiter.messagePlaceholder')}
                    className='w-full resize-y rounded-lg border border-border bg-background px-2.5 py-2 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-2 focus:ring-primary/30'
                />
            )}

            {recente !== null && recente < 24 && (
                <p className='mt-2.5 rounded-lg bg-amber-50 px-2.5 py-2 text-[12.5px] text-amber-800 dark:bg-amber-900/30 dark:text-amber-200'>
                    {t('aTraiter.dejaRelanceAvert', { quand: ilYa(t, recente), par: element.relances[0].mode === 'automatique' ? t('aTraiter.parAutomatique') : (element.relances[0].par || '—') })}
                </p>
            )}
            {erreur && <p role='alert' className='mt-2.5 text-[12.5px] text-destructive'>{erreur}</p>}

            <div className='mt-3 flex justify-end gap-2'>
                <button type='button' onClick={onFermer} disabled={envoi} className='inline-flex h-9 items-center rounded-lg px-3 text-sm font-medium text-muted-foreground transition-colors hover:bg-muted'>
                    {t('aTraiter.annuler')}
                </button>
                <button
                    type='button'
                    onClick={envoyer}
                    disabled={envoi || (un && groupes === null)}
                    className='inline-flex h-9 items-center gap-1.5 rounded-lg bg-primary px-3.5 text-sm font-semibold text-white transition-colors hover:bg-primary/90 disabled:opacity-60'
                >
                    {envoi ? <LuLoader2 size={14} className='animate-spin' /> : <LuBell size={14} aria-hidden='true' />}
                    {t('aTraiter.envoyerRelance')}
                </button>
            </div>
        </div>,
        document.body,
    );
}

/** `ouverte` : { elements, ancre } ou null. */
function RelancePopover({ ouverte, famille, onFermer, onTermine }) {
    if (!ouverte) return null;
    // Une clé par ouverture : changer d'élément repart d'un état propre.
    return <Popover key={ouverte.elements.map((e) => e.id).join('-')} ancre={ouverte.ancre} famille={famille} elements={ouverte.elements} onFermer={onFermer} onTermine={onTermine} />;
}

export default RelancePopover;
