import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useLocation, useNavigate, useNavigationType } from 'react-router-dom'
import MenuDeroulant from './MenuDeroulant'
import { fermeUneFenetreOuQuitte, useConfirmerDepart } from '../contexts/GardeDepartContext'
import { useConfirm } from '../contexts/ConfirmDialogContext'
import { toastErreur } from '../utils/erreurs'
import { useDropzone } from 'react-dropzone'
import { useTranslation } from 'react-i18next'
import { toast } from 'react-toastify'
import { LuMailPlus, LuSend, LuUploadCloud, LuInbox, LuCalendarClock, LuUsers, LuFileText, LuClipboardCheck, LuPlus } from 'react-icons/lu'
import { createDocument, updateDocument, getProchaineReferenceCourrier } from '../api/routes/document'
import { getCategorie } from '../api/routes/categorie'
import { getPersonnels } from '../api/routes/personnel'
import { getTypeDocuments } from '../api/routes/typeDocument'
import SelectRecherchable from './SelectRecherchable'
import { getFormData, getDisplayName } from '../utils/common'
import { genererPdfCourrierSortant } from '../utils/courrierPdf'
import { WizardChoiceCard } from './wizard/Wizard'
import FilePreviewCard from './FilePreviewCard'
import FileContentPreview from './FileContentPreview'
import DestinatairesNotificationField from './DestinatairesNotificationField'
import AnalyserIaBouton from './AnalyserIaBouton'

// Rôles qui ne signent jamais un courrier au nom de HIS — même exclusion
// que la liste des personnes concernées d'un appel (AppelForm.jsx).
const ROLES_NON_AUTEURS = ['Intervenant', 'Beneficiaire', 'Viewer']

const INPUT_CLASS = 'w-full rounded-lg border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary/30'
const LABEL_CLASS = 'block text-sm font-medium mb-1.5'

// Liste volontairement courte (demande explicite) — les anciennes
// combinaisons (LRAR+CS, LRAR+CS+Mail, Courrier+mail) sont retirées :
// "Courrier recommandé" seul suffit, le champ N° du recommandé juste en
// dessous apporte déjà cette précision sans avoir besoin d'une case à part.
// "Courrier recommandé" est retiré de la liste à l'entrant (voir plus bas) —
// ça n'a de sens qu'à l'envoi.
// « Main propre » (remise en main propre, avec ou sans décharge) vaut à
// l'envoi comme à la réception — ajouté sur demande le 2026-12-01.
const TYPES_ENVOI = ['Courrier simple', 'Courrier recommandé', 'Main propre', 'Mail', 'Colis']
// États "en cours" proposés à la création — les états "finaux" (Payé,
// Prélèvement, Traité) ne se choisissent plus ici : ils se posent depuis la
// fiche du document via les boutons de résolution, qui archivent le courrier
// dans la foulée (voir DocView.jsx / DocumentController::resoudreCourrier).
const ETATS_COURRIER = ['En attente', 'Enregistré', 'Déclaré', 'Déposé', 'Contesté', 'Répondu', 'N/C']

const FORM_VIDE = {
  typeEnvoi: '', numeroRecommande: '', nombreDocuments: '', dateEnvoi: '', dateReception: '',
  auteur: '', destinataire: '', adresse: '', expediteurNom: '', expediteurAdresse: '',
  objet: '', contenu: '', montant: '', etatCourrier: '', deadline: '',
  destinataires_mode: 'tous', destinataires_ids: [], texte_extrait: '',
}

/** En-tête de section réutilisé pour chaque groupe de champs — même vocabulaire visuel (icône + libellé en majuscule) que WizardStepHeader, sans le shell complet du wizard (formulaire dense, pas un parcours séquentiel). */
function SectionTitre({ icon: Icon, children }) {
  return (
    <p className='flex items-center gap-1.5 text-[11px] font-extrabold uppercase tracking-wider text-primary mt-1'>
      <Icon size={13} /> {children}
    </p>
  )
}

/**
 * "Nouveau courrier" — remplace le suivi fait jusqu'ici sur Google Sheets.
 * Deux dossiers réels existent déjà en base sous la catégorie ADMIN_DOC
 * (code 'ContratDossier') : "COURRIERS ENTRANTS" / "COURRIERS SORTANTS" —
 * on résout leurs vrais id une fois à l'ouverture, comme resoudreDestinationDemande()
 * le fait pour Congés/Réclamation (voir constants/typesDemande.js), pour ne
 * jamais dépendre d'un id figé qui changerait d'un environnement à l'autre.
 */
function CourrierForm({ dialogId = 'nouveauCourrier', onArchive, courrierAModifier, onModifie }) {
  const { t } = useTranslation()
  const confirm = useConfirm()
  const currentUserName = getDisplayName(JSON.parse(sessionStorage.getItem('user') || '{}'))
  const [personnels, setPersonnels] = useState([])

  useEffect(() => {
    getPersonnels().then(async (res) => res.ok && setPersonnels(await res.json())).catch(() => {})
  }, [])

  /**
   * Auteurs proposés pour un courrier sortant : tout le personnel INTERNE —
   * intervenants, bénéficiaires et comptes de consultation n'écrivent pas de
   * courrier au nom de HIS (même exclusion que AppelForm.jsx). L'auteur
   * enregistré reste un simple nom, d'où des options dont la valeur est le
   * nom lui-même : les courriers déjà archivés restent lisibles tels quels.
   */
  const auteursPossibles = useMemo(() => {
    const noms = personnels
      .filter((p) => !(p.user?.roles || []).some((r) => ROLES_NON_AUTEURS.includes(r.nom)))
      .map((p) => `${p.prenom || ''} ${p.nom || ''}`.trim())
      .filter(Boolean)
    // L'utilisateur courant reste proposé même si sa fiche personnel manque,
    // sinon son propre nom pré-rempli n'aurait aucune option correspondante.
    if (currentUserName && !noms.includes(currentUserName)) noms.push(currentUserName)
    return [...new Set(noms)].sort((a, b) => a.localeCompare(b, 'fr')).map((nom) => ({ value: nom, label: nom }))
  }, [personnels, currentUserName])
  const enModification = !!courrierAModifier
  const [sens, setSens] = useState(null)
  const [form, setForm] = useState(FORM_VIDE)
  const [fichier, setFichier] = useState(null)
  // Fichiers déposés en plus du scan principal (ex: la lettre reçue + une pièce
  // qui l'accompagnait) — un seul courrier enregistré, plusieurs fichiers
  // consultables depuis sa fiche (voir DocumentPieceJointe côté backend).
  const [piecesSupplementaires, setPiecesSupplementaires] = useState([])
  const [destination, setDestination] = useState(null)
  const [envoiEnCours, setEnvoiEnCours] = useState(false)
  const estCourrierRecommande = (form.typeEnvoi ? form.typeEnvoi.split(', ') : []).includes('Courrier recommandé')
  const location = useLocation()
  const navigate = useNavigate()

  // Saisie en cours = différente du formulaire tel qu'il était juste après
  // le choix du sens (ou le chargement du courrier à modifier).
  const formReference = useRef(JSON.stringify(FORM_VIDE))
  const saisieEnCours = sens !== null && (JSON.stringify(form) !== formReference.current || !!fichier || piecesSupplementaires.length > 0)
  // « Retour » sur une saisie en cours (revenir au choix du sens, ou fermer
  // la fenêtre) demande confirmation. ✕ et Échap restent des abandons
  // volontaires, sans question (voir GestionRetourFenetres).
  useConfirmerDepart(saisieEnCours, {
    titre: t('courrier.quitterSansEnregistrerTitre'),
    message: t('courrier.quitterSansEnregistrerTexte'),
    bloquer: (actuelle, suivante) => fermeUneFenetreOuQuitte(actuelle, suivante)
      || (!!actuelle.state?.__courrierSens && !suivante.state?.__courrierSens),
  })

  // Le choix « entrant / sortant » est une étape de l'historique : « retour »
  // depuis le formulaire ramène à ce choix au lieu de fermer la fenêtre.
  const typeNavigation = useNavigationType()
  useEffect(() => {
    if (typeNavigation !== 'POP') return
    if (sens !== null && !enModification && !location.state?.__courrierSens) setSens(null)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [location])

  // Pré-remplit à partir du courrier existant et ouvre directement le
  // formulaire, sans passer par l'écran "choisir le sens" (fixé à la
  // création, pas modifiable) — même dialogue que la création, juste avec
  // courrierAModifier renseigné (voir ouvrirModification() dans Courriers.jsx).
  useEffect(() => {
    if (!courrierAModifier) return
    setSens(courrierAModifier.sens_courrier)
    const initial = {
      typeEnvoi: courrierAModifier.type_envoi || '',
      numeroRecommande: courrierAModifier.numero_recommande || '',
      nombreDocuments: courrierAModifier.nombre_documents ?? '',
      dateEnvoi: courrierAModifier.date_envoi ? String(courrierAModifier.date_envoi).slice(0, 10) : '',
      dateReception: courrierAModifier.date_reception ? String(courrierAModifier.date_reception).slice(0, 10) : '',
      auteur: courrierAModifier.auteur || '',
      destinataire: courrierAModifier.destinataire_nom || '',
      adresse: courrierAModifier.destinataire_adresse || '',
      expediteurNom: courrierAModifier.expediteur_nom || '',
      expediteurAdresse: courrierAModifier.expediteur_adresse || '',
      objet: courrierAModifier.objet || '',
      contenu: courrierAModifier.resume || '',
      montant: courrierAModifier.montant ?? '',
      etatCourrier: courrierAModifier.etat_courrier || '',
      deadline: courrierAModifier.deadline_courrier ? String(courrierAModifier.deadline_courrier).slice(0, 10) : '',
      destinataires_mode: 'tous',
      destinataires_ids: [],
      texte_extrait: courrierAModifier.texte_extrait || '',
    }
    setForm(initial)
    formReference.current = JSON.stringify(initial)
  }, [courrierAModifier])

  useEffect(() => {
    getCategorie().then(async (res) => {
      if (!res.ok) return
      const categories = await res.json()
      const categorie = categories.find((c) => c.code === 'ContratDossier')
      if (!categorie) return
      const resTypes = await getTypeDocuments(categorie.id)
      if (!resTypes.ok) return
      const types = await resTypes.json()
      const typeEntrant = types.find((t) => t.libelle === 'COURRIERS ENTRANTS')
      const typeSortant = types.find((t) => t.libelle === 'COURRIERS SORTANTS')
      setDestination({ categorieId: categorie.id, typeEntrantId: typeEntrant?.id, typeSortantId: typeSortant?.id })
    }).catch(() => {})
  }, [])

  const onDrop = useCallback((acceptedFiles) => {
    if (acceptedFiles[0]) setFichier(acceptedFiles[0])
  }, [])
  const { getRootProps, getInputProps, isDragActive } = useDropzone({
    onDrop,
    accept: { 'application/pdf': ['.pdf'], 'image/jpeg': ['.jpg', '.jpeg'], 'image/png': ['.png'] },
    multiple: false,
  })

  function reinitialiser() {
    setSens(null)
    formReference.current = JSON.stringify(FORM_VIDE)
    setForm(FORM_VIDE)
    setFichier(null)
    setPiecesSupplementaires([])
  }

  function ajouterPiecesSupplementaires(fichiers) {
    setPiecesSupplementaires((prev) => [...prev, ...Array.from(fichiers)])
  }

  function retirerPieceSupplementaire(index) {
    setPiecesSupplementaires((prev) => prev.filter((_, i) => i !== index))
  }

  function choisirSens(valeur) {
    const aujourdHui = new Date().toISOString().slice(0, 10)
    const depart = {
      ...FORM_VIDE,
      dateEnvoi: aujourdHui,
      dateReception: aujourdHui,
      auteur: currentUserName,
      etatCourrier: valeur === 'entrant' ? 'En attente' : '',
    }
    setForm(depart)
    formReference.current = JSON.stringify(depart)
    setSens(valeur)
    const { pathname, search, hash } = window.location
    navigate({ pathname, search, hash }, { state: { ...(window.history.state?.usr || {}), __courrierSens: valeur } })
  }

  function fermerModal() {
    document.getElementById(dialogId)?.close()
    reinitialiser()
  }

  /**
   * Modifie un courrier existant — pas de fichier à (re)générer/envoyer (la
   * fiche/le scan déjà archivé reste tel quel, seules les métadonnées
   * changent), et titre/référence restent ceux d'origine plutôt que
   * regénérés (voir DocumentController::update(), étendu pour accepter les
   * champs propres au courrier en plus des champs génériques).
   */
  async function modifier(e) {
    e.preventDefault()
    setEnvoiEnCours(true)
    try {
      const donnees = {
        category_id: courrierAModifier.categorie_id,
        type_document_id: courrierAModifier.type_document_id,
        titre: courrierAModifier.titre_document,
        reference: courrierAModifier.code_reference,
        auteur: form.auteur || currentUserName,
        resume: form.contenu,
        objet: form.objet,
        type_envoi: form.typeEnvoi,
        numero_recommande: estCourrierRecommande ? form.numeroRecommande : undefined,
        nombre_documents: form.nombreDocuments || undefined,
        date_envoi: form.dateEnvoi || undefined,
        date_reception: sens === 'entrant' ? form.dateReception : undefined,
        expediteur_nom: sens === 'entrant' ? form.expediteurNom : undefined,
        expediteur_adresse: sens === 'entrant' ? form.expediteurAdresse : undefined,
        destinataire_nom: form.destinataire,
        destinataire_adresse: form.adresse,
        montant: sens === 'entrant' ? (form.montant || undefined) : undefined,
        etat_courrier: sens === 'entrant' ? form.etatCourrier : undefined,
        deadline_courrier: sens === 'entrant' ? (form.deadline || undefined) : undefined,
      }
      const res = await updateDocument(courrierAModifier.id, donnees)
      if (res.status !== 200) {
        toast.error(t('courrier.enregistrementEchoue'))
        return
      }
      toast.success(t('courrier.courrierModifie'))
      document.getElementById(dialogId)?.close()
      reinitialiser()
      onModifie && onModifie()
    } catch (error) {
      console.log(error)
      toast.error(t('courrier.enregistrementEchoue'))
    } finally {
      setEnvoiEnCours(false)
    }
  }

  async function envoyer(e) {
    e.preventDefault()
    if (!destination || !destination.typeEntrantId || !destination.typeSortantId) {
      toast.error(t('courrier.dossierIndisponible'))
      return
    }
    if (sens === 'entrant' && !fichier) {
      toast.warning(t('courrier.fichierObligatoire'))
      return
    }
    if (sens === 'sortant' && !form.typeEnvoi) {
      toast.warning(t('courrier.typeEnvoiObligatoire'))
      return
    }

    setEnvoiEnCours(true)
    try {
      const typeDocumentId = sens === 'entrant' ? destination.typeEntrantId : destination.typeSortantId
      // Aperçu de la référence CRE-/CRS- (voir DocumentController::
      // prochaineReferenceCourrier()) — store() la recalcule de toute façon à
      // l'enregistrement (source de vérité), cet aperçu ne sert qu'à
      // l'imprimer sur la fiche PDF générée côté sortant avant l'archivage.
      const dateReferenceCourrier = sens === 'entrant' ? form.dateReception : form.dateEnvoi
      const resReference = await getProchaineReferenceCourrier(sens, dateReferenceCourrier || undefined)
      const { reference } = resReference.status === 200 ? await resReference.json() : { reference: `${sens === 'entrant' ? 'CRE' : 'CRS'}-${Date.now().toString(36).toUpperCase()}` }
      // Le titre reprend l'objet : on le plafonne à 255 caractères (la limite du serveur),
      // sinon un objet long faisait refuser tout le courrier.
      const titreComplet = `${sens === 'entrant' ? t('courrier.courrierEntrant') : t('courrier.courrierSortant')} — ${form.objet || reference}`
      const titre = titreComplet.length > 255 ? `${titreComplet.slice(0, 254)}…` : titreComplet

      let fichierAEnvoyer = fichier
      if (sens === 'sortant') {
        const blob = await genererPdfCourrierSortant({
          reference, typeEnvoi: form.typeEnvoi, numeroRecommande: form.numeroRecommande,
          nombreDocuments: form.nombreDocuments, dateEnvoi: form.dateEnvoi, auteur: form.auteur,
          destinataire: form.destinataire, adresse: form.adresse, objet: form.objet, contenu: form.contenu,
        })
        // Un scan optionnel reste possible (dropzone affichée aussi pour le
        // sortant) — dans ce cas c'est lui qui prime sur la fiche générée,
        // qui reste alors uniquement le résumé archivé.
        fichierAEnvoyer = fichier || new File([blob], `${titre}.pdf`, { type: 'application/pdf' })
      }

      const donnees = {
        category_id: destination.categorieId,
        type_document_id: typeDocumentId,
        titre,
        auteur: form.auteur || currentUserName,
        resume: form.contenu,
        objet: form.objet,
        reference,
        file_create_date: Date.now(),
        sens_courrier: sens,
        type_envoi: form.typeEnvoi,
        numero_recommande: estCourrierRecommande ? form.numeroRecommande : undefined,
        nombre_documents: form.nombreDocuments || undefined,
        date_envoi: form.dateEnvoi || undefined,
        date_reception: sens === 'entrant' ? form.dateReception : undefined,
        expediteur_nom: sens === 'entrant' ? form.expediteurNom : undefined,
        expediteur_adresse: sens === 'entrant' ? form.expediteurAdresse : undefined,
        destinataire_nom: form.destinataire,
        destinataire_adresse: form.adresse,
        montant: sens === 'entrant' ? (form.montant || undefined) : undefined,
        etat_courrier: sens === 'entrant' ? form.etatCourrier : undefined,
        deadline_courrier: sens === 'entrant' ? (form.deadline || undefined) : undefined,
        // Sortant : personne à prévenir par défaut (juste un enregistrement de
        // suivi, pas d'action attendue de qui que ce soit) — sans ce choix
        // explicite, le backend retomberait sur "tous" par défaut (voir
        // DocumentController::store()), ce qui notifierait tout le personnel
        // à chaque courrier sortant archivé.
        destinataires_mode: sens === 'entrant' ? form.destinataires_mode : 'aucune',
        destinataires_ids: sens === 'entrant' ? form.destinataires_ids : undefined,
        // Texte lu par l'IA sur le scan déposé (voir AnalyserIaBouton) — rend
        // le courrier retrouvable par son contenu, pas juste son objet/titre
        // (même champ que l'archivage générique, voir DocumentController::store()).
        texte_extrait: form.texte_extrait || undefined,
      }

      let res = await createDocument(donnees, fichierAEnvoyer, piecesSupplementaires)

      if (res.status === 409) {
        // Fichier strictement identique à un document déjà archivé (voir
        // DocumentController::store()) : on prévient, et la personne choisit
        // d'enregistrer quand même — comme dans ArchiverDocumentModal.jsx. Sans ce
        // choix, un courrier dont le scan ressemble à un autre ne pouvait jamais
        // être enregistré.
        const { document_existant: doublon } = await res.json().catch(() => ({}))
        const veutContinuer = await confirm({
          message: t('courrier.documentDejaExistantQuestion', { titre: doublon?.titre_document || '—' }),
          danger: false,
          confirmLabel: t('openFolder.archiverQuandMeme'),
        })
        if (!veutContinuer) return
        res = await createDocument({ ...donnees, ignorer_doublon: true }, fichierAEnvoyer, piecesSupplementaires)
      }

      if (res.status !== 201) {
        await toastErreur(res)
        return
      }

      toast.success(t('courrier.courrierEnregistre'))
      fermerModal()
      onArchive && onArchive()
    } catch (error) {
      console.log(error)
      // « Failed to fetch » : la requête n'a pas atteint le serveur (réseau
      // coupé, connexion TLS refusée par un pare-feu ou un antivirus...) —
      // contrairement à un refus du serveur, rien n'a été enregistré et il
      // suffit de réessayer. La saisie reste dans le formulaire.
      if (error instanceof TypeError) toast.error(t('courrier.connexionInterrompue'))
      else toastErreur(error)
    } finally {
      setEnvoiEnCours(false)
    }
  }

  return (
    <dialog id={dialogId} className='modal' onClose={reinitialiser}>
      <div className='modal-box w-11/12 max-w-xl rounded-2xl max-h-[85vh] overflow-y-auto'>
        <div className='flex items-center justify-between mb-1'>
          <h3 className='text-lg font-semibold flex items-center gap-2'>
            <LuMailPlus className='text-primary' /> {enModification ? t('courrier.modifierCourrier') : t('courrier.nouveauCourrier')}
          </h3>
          <form method='dialog'>
            <button className='btn btn-sm btn-ghost btn-circle' onClick={reinitialiser}>✕</button>
          </form>
        </div>

        {!sens ? (
          <div className='flex flex-col gap-2.5 py-3'>
            <p className='text-sm text-muted-foreground mb-1'>{t('courrier.choisirSens')}</p>
            <WizardChoiceCard icon={LuInbox} label={t('courrier.courrierEntrant')} picked={false} onClick={() => choisirSens('entrant')} />
            <WizardChoiceCard icon={LuSend} label={t('courrier.courrierSortant')} picked={false} onClick={() => choisirSens('sortant')} delayMs={60} />
          </div>
        ) : (
          <form onSubmit={enModification ? modifier : envoyer} className='flex flex-col gap-3 py-2'>
            <div className='flex items-center justify-between'>
              <span className='inline-flex items-center gap-1.5 text-xs font-semibold text-primary bg-primary/10 rounded-full px-2.5 py-1'>
                {sens === 'entrant' ? <LuInbox size={12} /> : <LuSend size={12} />}
                {sens === 'entrant' ? t('courrier.courrierEntrant') : t('courrier.courrierSortant')}
              </span>
              {!enModification && (
                <button type='button' onClick={() => (location.state?.__courrierSens ? navigate(-1) : setSens(null))} className='text-xs text-muted-foreground hover:text-foreground'>
                  {t('courrier.changerSens')}
                </button>
              )}
            </div>

            {/* Le fichier/scan déjà archivé n'est pas modifiable ici — seules
                les métadonnées le sont (voir modifier() plus haut). */}
            {!enModification && sens && (
              <div {...getRootProps()} className='relative border-2 border-dashed border-primary/30 hover:border-primary/50 p-3 rounded-xl transition-colors cursor-pointer flex flex-col gap-2'>
                <input {...getInputProps()} />
                {fichier ? (
                  <>
                    <FilePreviewCard file={fichier} onRemove={(e) => { e.stopPropagation(); setFichier(null) }} />
                    <FileContentPreview file={fichier} />
                  </>
                ) : (
                  <div className='flex items-center flex-col gap-2 justify-center py-6 text-center'>
                    <LuUploadCloud className='text-primary' size={32} />
                    <p className='text-sm font-medium'>
                      {isDragActive ? t('openFolder.deposerFichierIci') : (sens === 'entrant' ? t('courrier.deposerScan') : t('courrier.deposerScanOptionnel'))}
                    </p>
                  </div>
                )}
              </div>
            )}

            {/* Fichiers en plus du scan principal (ex: une pièce qui
                accompagnait la lettre) — un seul courrier enregistré,
                consultable ensuite depuis sa fiche (voir DocView.jsx). */}
            {!enModification && sens && (
              <div className='flex flex-col gap-2'>
                {piecesSupplementaires.map((f, i) => (
                  <FilePreviewCard key={i} file={f} compact onRemove={() => retirerPieceSupplementaire(i)} />
                ))}
                <label className='flex items-center justify-center gap-1.5 rounded-lg border border-dashed border-border px-3 py-2 text-xs font-medium text-muted-foreground hover:text-foreground hover:border-primary/40 cursor-pointer transition-colors'>
                  <LuPlus size={13} /> {t('courrier.ajouterFichierSupplementaire')}
                  <input type='file' multiple className='hidden' onChange={(e) => { if (e.target.files.length) ajouterPiecesSupplementaires(e.target.files); e.target.value = '' }} />
                </label>
              </div>
            )}

            {!enModification && fichier && (
              <AnalyserIaBouton
                file={fichier}
                onResultat={(s) => setForm((f) => ({
                  ...f,
                  objet: s.objet_suggere || f.objet,
                  contenu: s.resume_suggere || f.contenu,
                  texte_extrait: s.texte_extrait || f.texte_extrait,
                }))}
              />
            )}

            <SectionTitre icon={LuCalendarClock}>{t('courrier.sectionEnvoi')}</SectionTitre>
            <div className='rounded-xl border border-border/70 p-3.5 flex flex-col gap-3'>
              <div className='grid grid-cols-2 gap-3'>
                {sens === 'entrant' && (
                  <div>
                    <label className={LABEL_CLASS}>{t('courrier.dateReception')} <span className='text-red-500'>*</span></label>
                    <input type='date' name='dateReception' value={form.dateReception} onChange={(e) => getFormData(e, setForm)} required className={INPUT_CLASS} />
                  </div>
                )}
                <div>
                  <label className={LABEL_CLASS}>{t('courrier.dateEnvoi')}</label>
                  <input type='date' name='dateEnvoi' value={form.dateEnvoi} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                </div>
              </div>
              <div className='grid grid-cols-2 gap-3'>
                <div>
                  <label className={LABEL_CLASS}>{t('courrier.typeEnvoi')} <span className='text-red-500'>*</span></label>
                  <div className='flex flex-col gap-0.5 rounded-lg border border-border bg-background px-3 py-1.5'>
                    {/* "Courrier recommandé" n'a de sens qu'à l'envoi (on choisit ce
                        mode d'envoi pour tracer la remise) — à la réception, on ne
                        fait que constater ce qui est arrivé parmi les 3 formats
                        simples, jamais "recommandé" en tant que tel. */}
                    {(sens === 'entrant' ? TYPES_ENVOI.filter((v) => v !== 'Courrier recommandé') : TYPES_ENVOI).map((v) => {
                      const selection = form.typeEnvoi ? form.typeEnvoi.split(', ') : []
                      const coche = selection.includes(v)
                      return (
                        <label key={v} className='flex items-center gap-2.5 py-1 text-sm cursor-pointer'>
                          <input
                            type='checkbox'
                            checked={coche}
                            onChange={() => {
                              const nouvelles = coche ? selection.filter((x) => x !== v) : [...selection, v]
                              setForm((f) => ({
                                ...f,
                                typeEnvoi: nouvelles.join(', '),
                                // Le N° du recommandé n'a plus de sens si "Courrier
                                // recommandé" est décoché — on l'efface plutôt
                                // que de le laisser traîner invisible dans le formulaire.
                                numeroRecommande: nouvelles.includes('Courrier recommandé') ? f.numeroRecommande : '',
                              }))
                            }}
                            className='shrink-0'
                          />
                          {v}
                        </label>
                      )
                    })}
                  </div>
                </div>
                <div>
                  <label className={LABEL_CLASS}>{t('courrier.nombreDocuments')}</label>
                  <input type='number' min='0' name='nombreDocuments' value={form.nombreDocuments} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                </div>
              </div>
              {(estCourrierRecommande || sens === 'sortant') && (
                <div className='grid grid-cols-2 gap-3'>
                  {estCourrierRecommande && (
                    <div>
                      <label className={LABEL_CLASS}>{t('courrier.numeroRecommande')} <span className='text-red-500'>*</span></label>
                      <input type='text' name='numeroRecommande' value={form.numeroRecommande} onChange={(e) => getFormData(e, setForm)} required className={INPUT_CLASS} />
                    </div>
                  )}
                  {sens === 'sortant' && (
                    <div>
                      <label className={LABEL_CLASS}>{t('courrier.auteurCourrier')}</label>
                      {/* Tout le personnel interne, pas seulement qui saisit :
                          on archive souvent le courrier signé par quelqu'un
                          d'autre (voir auteursPossibles). */}
                      <SelectRecherchable
                        options={auteursPossibles}
                        value={form.auteur}
                        onChange={(valeur) => setForm((f) => ({ ...f, auteur: valeur }))}
                        placeholder={t('courrier.auteurCourrier')}
                      />
                    </div>
                  )}
                </div>
              )}
            </div>

            <SectionTitre icon={LuUsers}>{t('courrier.sectionCorrespondant')}</SectionTitre>
            <div className='rounded-xl border border-border/70 p-3.5 flex flex-col gap-3'>
              {sens === 'entrant' && (
                <div className='grid grid-cols-2 gap-3'>
                  <div>
                    <label className={LABEL_CLASS}>{t('courrier.expediteur')}</label>
                    <input type='text' name='expediteurNom' value={form.expediteurNom} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                  </div>
                  <div>
                    <label className={LABEL_CLASS}>{t('courrier.adresseExpediteur')}</label>
                    <input type='text' name='expediteurAdresse' value={form.expediteurAdresse} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                  </div>
                </div>
              )}
              <div className='grid grid-cols-2 gap-3'>
                <div>
                  <label className={LABEL_CLASS}>{t('courrier.destinataire')} <span className='text-red-500'>*</span></label>
                  <input type='text' name='destinataire' value={form.destinataire} onChange={(e) => getFormData(e, setForm)} required className={INPUT_CLASS} />
                </div>
                <div>
                  <label className={LABEL_CLASS}>{t('courrier.adresse')}</label>
                  <input type='text' name='adresse' value={form.adresse} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                </div>
              </div>
            </div>

            <SectionTitre icon={LuFileText}>{t('courrier.sectionContenu')}</SectionTitre>
            <div className='rounded-xl border border-border/70 p-3.5 flex flex-col gap-3'>
              <div>
                <label className={LABEL_CLASS}>{t('courrier.objet')} <span className='text-red-500'>*</span></label>
                <input type='text' name='objet' value={form.objet} onChange={(e) => getFormData(e, setForm)} required maxLength={255} className={INPUT_CLASS} />
              </div>
              <div>
                <label className={LABEL_CLASS}>{t('courrier.contenu')}</label>
                <textarea name='contenu' value={form.contenu} onChange={(e) => getFormData(e, setForm)} rows={3} className={INPUT_CLASS} />
              </div>
            </div>

            {sens === 'entrant' && (
              <>
                <SectionTitre icon={LuClipboardCheck}>{t('courrier.sectionSuivi')}</SectionTitre>
                <div className='rounded-xl border border-border/70 p-3.5 flex flex-col gap-3'>
                  <div className='grid grid-cols-2 gap-3'>
                    <div>
                      <label className={LABEL_CLASS}>{t('courrier.montant')}</label>
                      <input type='number' min='0' step='0.01' name='montant' value={form.montant} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                    </div>
                    <div>
                      <label className={LABEL_CLASS}>{t('courrier.deadline')}</label>
                      <input type='date' name='deadline' value={form.deadline} onChange={(e) => getFormData(e, setForm)} className={INPUT_CLASS} />
                    </div>
                  </div>
                  <div>
                    <label className={LABEL_CLASS}>{t('courrier.etat')} <span className='text-red-500'>*</span></label>
                    <MenuDeroulant
                      className='w-full'
                      boutonClassName='w-full'
                      value={form.etatCourrier}
                      onChange={(v) => getFormData({ target: { name: 'etatCourrier', value: v } }, setForm)}
                      options={ETATS_COURRIER.map((v) => ({ value: v, label: v }))}
                    />
                  </div>
                </div>

                {/* Pas de nouvelle notification à chaque modification — voir
                    modifier() plus haut, seule la création prévient. */}
                {!enModification && (
                  <DestinatairesNotificationField
                    mode={form.destinataires_mode}
                    selectionIds={form.destinataires_ids}
                    onChange={(patch) => setForm((prev) => ({ ...prev, ...patch }))}
                  />
                )}
              </>
            )}

            <button
              type='submit'
              disabled={envoiEnCours}
              className='mt-2 flex items-center justify-center gap-2 rounded-xl bg-gradient-to-br from-accent to-[#D9A80A] px-4 py-3 text-sm font-bold text-accent-foreground shadow-lg shadow-accent/40 transition-all duration-150 active:scale-95 disabled:opacity-60'
            >
              <LuSend size={15} /> {envoiEnCours
                ? t('courrier.enregistrementEnCours')
                : (enModification ? t('courrier.enregistrerModifications') : t('courrier.enregistrer'))}
            </button>
          </form>
        )}
      </div>
      <form method='dialog' className='modal-backdrop'>
        <button onClick={reinitialiser}>close</button>
      </form>
    </dialog>
  )
}

export default CourrierForm
