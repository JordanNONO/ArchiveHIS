import React from 'react';
import { useTranslation } from 'react-i18next';
import { LuArrowDown, LuArrowUp, LuArrowUpDown, LuBell, LuCheck, LuExternalLink, LuPanelRight, LuPhone } from 'react-icons/lu';
import MenuActions from '../MenuActions';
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

function TableauTraitement({
    famille, elements, tri, selection, droits,
    onTri, onBasculer, onToutBasculer, onRelancer, onTraiter, onDetail, onOuvrir,
}) {
    const { t, i18n } = useTranslation();
    const colonnes = colonnesDe(famille, t, i18n);
    const peutRelancer = famille !== 'cheques' && !!droits?.relancer?.[famille];
    const peutTraiter = (famille === 'appels' || famille === 'cheques') && !!droits?.traiter?.[famille];
    const toutCoche = elements.length > 0 && elements.every((e) => selection.has(e.id));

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
                        const menu = [
                            { libelle: t('aTraiter.ouvrirDetail'), icone: <LuPanelRight size={15} />, onClick: () => onDetail(e) },
                            { libelle: t('aTraiter.ouvrir'), icone: <LuExternalLink size={15} />, onClick: () => onOuvrir(e) },
                            famille === 'appels' && e.telephone ? { libelle: t('aTraiter.rappeler', { tel: e.telephone }), icone: <LuPhone size={15} />, onClick: () => { window.location.href = `tel:${String(e.telephone).replace(/\s/g, '')}`; } } : null,
                            famille === 'appels' && peutTraiter ? { libelle: t('aTraiter.marquerTraite'), icone: <LuCheck size={15} />, onClick: () => onTraiter(e) } : null,
                        ];

                        return (
                            <tr
                                key={e.id}
                                onClick={() => onDetail(e)}
                                className={`cursor-pointer border-b border-border/60 transition-colors last:border-b-0 hover:bg-muted/40 ${coche ? 'bg-primary/5' : ''}`}
                            >
                                <td
                                    onClick={(ev) => ev.stopPropagation()}
                                    className={`w-10 py-3 pl-4 pr-0 ${e.en_retard ? 'border-l-[3px] border-l-destructive pl-[13px]' : ''}`}
                                >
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
