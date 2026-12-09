import React, { useState, useEffect, useRef, useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import { LuLoader2 } from 'react-icons/lu';
import mammoth from 'mammoth';
import './DocxReader.css';

const STYLES_WORD = [
  "p[style-name='Title'] => h1:fresh",
  "p[style-name='Titre'] => h1:fresh",
  "p[style-name='Subtitle'] => h2:fresh",
  "p[style-name='Sous-titre'] => h2:fresh",
];

const BALISES_INTERDITES = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'link', 'meta', 'base'];

/** mammoth ne filtre rien : un .docx déposé de l'extérieur ne doit pas pouvoir exécuter de code. */
export function assainir(html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  doc.querySelectorAll(BALISES_INTERDITES.join(',')).forEach((n) => n.remove());
  doc.body.querySelectorAll('*').forEach((el) => {
    [...el.attributes].forEach((a) => {
      const nom = a.name.toLowerCase();
      if (nom.startsWith('on') || (['href', 'src'].includes(nom) && /^\s*(javascript|vbscript):/i.test(a.value))) {
        el.removeAttribute(a.name);
      }
    });
    if (el.tagName === 'A') {
      el.setAttribute('target', '_blank');
      el.setAttribute('rel', 'noopener noreferrer');
    }
  });
  return doc.body.innerHTML;
}

/**
 * Lecture d'un .docx sur une « feuille » blanche. `onFinAtteinte` signale que la
 * lecture est allée jusqu'en bas (ou que le document tient sans défiler) : c'est
 * ce qui débloque « Lu et approuvé » dans DocView.
 */
const DocxReader = ({ fileUrl, onFinAtteinte }) => {
  const { t } = useTranslation();
  const [content, setContent] = useState('');
  const [etat, setEtat] = useState('chargement');
  const conteneurRef = useRef(null);
  const finDejaSignaleeRef = useRef(false);

  useEffect(() => {
    let annule = false;
    finDejaSignaleeRef.current = false;
    setEtat('chargement');
    (async () => {
      try {
        const reponse = await fetch(fileUrl);
        if (!reponse.ok) throw new Error(String(reponse.status));
        const arrayBuffer = await reponse.arrayBuffer();
        const resultat = await mammoth.convertToHtml({ arrayBuffer }, { styleMap: STYLES_WORD });
        if (annule) return;
        setContent(assainir(resultat.value));
        setEtat('pret');
      } catch (err) {
        if (!annule) setEtat('erreur');
      }
    })();
    return () => { annule = true; };
  }, [fileUrl]);

  const signalerSiFin = useCallback(() => {
    const el = conteneurRef.current;
    if (!el || finDejaSignaleeRef.current) return;
    if (el.scrollHeight - el.scrollTop - el.clientHeight < 24) {
      finDejaSignaleeRef.current = true;
      onFinAtteinte?.();
    }
  }, [onFinAtteinte]);

  useEffect(() => {
    if (etat === 'pret') signalerSiFin();
  }, [etat, content, signalerSiFin]);

  if (etat === 'chargement') {
    return (
      <div className='flex h-40 items-center justify-center rounded-lg bg-muted'>
        <LuLoader2 size={22} className='animate-spin text-muted-foreground' aria-label={t('commun.chargement')} />
      </div>
    );
  }
  if (etat === 'erreur') {
    return <p className='rounded-lg bg-muted p-6 text-center text-sm text-muted-foreground'>{t('docView.apercuIndisponible')}</p>;
  }

  return (
    <div ref={conteneurRef} onScroll={signalerSiFin} className='max-h-[80vh] overflow-auto rounded-lg bg-muted p-2 sm:p-6'>
      <div className='docx-feuille mx-auto max-w-[820px] rounded-sm px-5 py-6 shadow-sm sm:px-12 sm:py-12' dangerouslySetInnerHTML={{ __html: content }} />
    </div>
  );
};

export default DocxReader;
