import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { LuArrowDown, LuArrowUp, LuArrowUpDown, LuBell, LuCheck, LuExternalLink, LuPanelRight, LuPhone } from 'react-icons/lu';
import MenuActions from '../MenuActions';
import MenuDeroulant from '../MenuDeroulant';
import { colonnesDe } from './colonnes';

/**
 * Le tableau d'une famille de la page « À traiter » : colonnes propres à la
 * famille, tri par colonne, sélection multiple, un bouton Relancer par ligne
 * et un menu « ⋯ » pour le reste. Un clic sur une ligne ouvre son détail.
 */

const classeBouton = 'inline-flex h-8 items-center gap-1.5 rounded-lg border border-border bg-card px-3 text-[13px] font-medium text-foreground transition-colors hover:bg-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';
const classeBoutonPrincipal = 'inline-flex h-8 items-center gap-1.5 rounded-lg border border-primary bg-primary px-3 text-[13px] font-semibold text-white transition-colors hover:bg-primary/90 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';

function FlecheTri({ actif, sens }) {
    if (!actif) return <LuArrowUpDown size={11} className='opacity-40' aria-hidden='true' />;
    return sens === 'asc' ? <LuArrowUp size={11} className='text-primary' aria-hidden='true' /> : <LuArrowDown size={11} className='text-primary' aria-hidden='true' />;
}

/** Écran étroit (téléphone) : on affiche des cartes au lieu du tableau, qui obligerait à faire défiler de côté. */
function useEcranEtroit() {
    const requete = '(max-width: 767px)';
    const lire = () => typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(requete).matches;
    const [etroit, setEtroit] = useState(lire);
    useEffect(() => {
        if (typeof window.matchMedia !== 'function') return undefined;
        const mq = window.matchMedia(requete);
        const maj = () => setEtroit(mq.matches);
        maj();
        if (mq.addEventListener) { mq.addEventListener('change', maj); return () => mq.removeEventListener('change', maj); }
        mq.addListener(maj);
        return () => mq.removeListener(maj);
    }, []);
    return etroit;
}

function TableauTraitement({
    famille, elements, tri, selection, droits,
    onTri, onBasculer, onToutBasculer, onRelancer, onTraiter, onDetail, onOuvrir,
}) {
    const { t, i18n } = useTranslation();
    const etroit = useEcranEtroit();
    const colonnes = colonnesDe(famille, t, i18n);
    const peutRelancer = famille !== 'cheques' && !!droits?.relancer?.[famille];
    const peutTraiter = (famille === 'appels' || famille === 'cheques') && !!droits?.traiter?.[famille];
    const toutCoche = elements.length > 0 && elements.every((e) => selection.has(e.id));

    const menuDe = (e) => [
        { libelle: t('aTraiter.ouvrirDetail'), icone: <LuPanelRight size={15} />, onClick: () => onDetail(e) },
        { libelle: t('aTraiter.ouvrir'), icone: <LuExternalLink size={15} />, onClick: () => onOuvrir(e) },
        famille === 'appels' && e.telephone ? { libelle: t('aTraiter.rappeler', { tel: e.telephone }), icone: <LuPhone size={15} />, onClick: () => { window.location.href = `tel:${String(e.telephone).replace(/\s/g, '')}`; } } : null,
        famille === 'appels' && peutTraiter ? { libelle: t('aTraiter.marquerTraite'), icone: <LuCheck size={15} />, onClick: () => onTraiter(e) } : null,
    ];

    if (etroit) {
        const [premiere, ...autres] = colonnes;
        const triables = colonnes.filter((c) => c.tri);
        return (
            <div>
                <div className='flex items-center gap-3 border-b border-border bg-muted/50 px-4 py-2.5'>
                    <input
                        type='checkbox'
                        checked={toutCoche}
                        onChange={(ev) => onToutBasculer(elements.map((e) => e.id), ev.target.checked)}
                        aria-label={t('aTraiter.toutSelectionner')}
                        className='h-4 w-4 shrink-0 cursor-pointer accent-primary'
                    />
                    <MenuDeroulant
                        value={tri.cle}
                        onChange={(cle) => { if (cle !== tri.cle) onTri(cle); }}
                        options={triables.map((c) => ({ value: c.tri, label: c.libelle }))}
                        className='min-w-0 flex-1'
                        boutonClassName='h-9 w-full rounded-lg bg-card text-[13px]'
                    />
                    <button
                        type='button'
                        onClick={() => onTri(tri.cle)}
                        aria-label={triables.find((c) => c.tri === tri.cle)?.libelle}
                        className='flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border bg-card hover:bg-muted'
                    >
                        <FlecheTri actif sens={tri.sens} />
                    </button>
                </div>
                <ul>
                    {elements.map((e) => {
                        const coche = selection.has(e.id);
                        return (
                            <li key={e.id} onClick={() => onDetail(e)} className={`cursor-pointer border-b border-border/60 px-4 py-3.5 last:border-b-0 ${coche ? 'bg-primary/5' : ''}`}>
                                <div className='flex items-start gap-3'>
                                    <input
                                        type='checkbox'
                                        checked={coche}
                                        onClick={(ev) => ev.stopPropagation()}
                                        onChange={() => onBasculer(e.id)}
                                        aria-label={t('aTraiter.selectionner')}
                                        className='mt-1 h-4 w-4 shrink-0 cursor-pointer accent-primary'
                                    />
                                    <div className='min-w-0 flex-1'>{premiere.rendu(e)}</div>
                                </div>
                                <dl className='ml-7 mt-2.5 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px]'>
                                    {autres.map((c) => (
                                        <div key={c.cle} className='min-w-0'>
                                            <dt className='text-[11px] font-semibold uppercase tracking-wider text-muted-foreground'>{c.libelle}</dt>
                                            <dd className='mt-0.5 min-w-0 break-words'>{c.rendu(e)}</dd>
                                        </div>
                                    ))}
                                </dl>
                                <div className='ml-7 mt-3 flex items-center gap-2' onClick={(ev) => ev.stopPropagation()}>
                                    {peutRelancer && (
                                        <button type='button' onClick={(ev) => onRelancer([e], ev.currentTarget)} className={`${classeBouton} h-9 flex-1 justify-center`}>
                                            <LuBell size={14} aria-hidden='true' /> {t('aTraiter.relancer')}
                                        </button>
                                    )}
                                    {famille === 'cheques' && peutTraiter && (
                                        <button type='button' onClick={() => onTraiter(e)} className={`${classeBoutonPrincipal} h-9 flex-1 justify-center`}>
                                            <LuCheck size={14} aria-hidden='true' /> {t('aTraiter.marquerTraite')}
                                        </button>
                                    )}
                                    <MenuActions libelle={t('aTraiter.autresActions')} items={menuDe(e)} />
                                </div>
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    }

    return (
        <div className='overflow-x-auto'>
            <table className='w-full border-collapse text-sm'>
                <thead>
                    <tr className='bg-muted/50 text-left'>
                        <th scope='col' className='w-10 border-b border-border py-2.5 pl-4 pr-0'>
                            <input
                                type='checkbox'
                                checked={toutCoche}
                                onChange={(ev) => onToutBasculer(elements.map((e) => e.id), ev.target.checked)}
                                aria-label={t('aTraiter.toutSelectionner')}
                                className='h-4 w-4 cursor-pointer accent-primary'
                            />
                        </th>
                        {colonnes.map((c) => {
                            const actif = tri.cle === c.tri;
                            return (
                                <th
                                    key={c.cle}
                                    scope='col'
                                    aria-sort={c.tri && actif ? (tri.sens === 'asc' ? 'ascending' : 'descending') : undefined}
                                    className='whitespace-nowrap border-b border-border px-3.5 py-2.5 text-[11.5px] font-semibold uppercase tracking-wider text-muted-foreground'
                                >
                                    {c.tri ? (
                                        <button type='button' onClick={() => onTri(c.tri)} className='inline-flex items-center gap-1.5 rounded transition-colors hover:text-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40'>
                                            {c.libelle} <FlecheTri actif={actif} sens={tri.sens} />
                                        </button>
                                    ) : c.libelle}
                                </th>
                            );
                        })}
                        <th scope='col' className='w-px border-b border-border px-3'><span className='sr-only'>{t('aTraiter.actions')}</span></th>
                    </tr>
                </thead>
                <tbody>
                    {elements.map((e) => {
                        const coche = selection.has(e.id);
                        const menu = menuDe(e);

                        return (
                            <tr
                                key={e.id}
                                onClick={() => onDetail(e)}
                                className={`cursor-pointer border-b border-border/60 transition-colors last:border-b-0 hover:bg-muted/40 ${coche ? 'bg-primary/5' : ''}`}
                            >
                                <td onClick={(ev) => ev.stopPropagation()} className='w-10 py-3 pl-4 pr-0'>
                                    <input
                                        type='checkbox'
                                        checked={coche}
                                        onChange={() => onBasculer(e.id)}
                                        aria-label={t('aTraiter.selectionner')}
                                        className='h-4 w-4 cursor-pointer accent-primary'
                                    />
                                </td>
                                {colonnes.map((c) => <td key={c.cle} className='px-3.5 py-3 align-middle'>{c.rendu(e)}</td>)}
                                <td className='whitespace-nowrap px-3 py-2 text-right align-middle' onClick={(ev) => ev.stopPropagation()}>
                                    <span className='inline-flex items-center gap-1.5'>
                                        {peutRelancer && (
                                            <button type='button' onClick={(ev) => onRelancer([e], ev.currentTarget)} className={classeBouton}>
                                                <LuBell size={14} aria-hidden='true' /> {t('aTraiter.relancer')}
                                            </button>
                                        )}
                                        {famille === 'cheques' && peutTraiter && (
                                            <button type='button' onClick={() => onTraiter(e)} className={classeBoutonPrincipal}>
                                                <LuCheck size={14} aria-hidden='true' /> {t('aTraiter.marquerTraite')}
                                            </button>
                                        )}
                                        <MenuActions libelle={t('aTraiter.autresActions')} items={menu} />
                                    </span>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

export default TableauTraitement;
