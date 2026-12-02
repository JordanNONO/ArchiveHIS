import React, { useEffect, useRef, useState } from 'react';
import { useFermetureParRetour } from '../hooks/useFermetureParRetour';
import { fermeUneFenetreOuQuitte, useConfirmerDepart } from '../contexts/GardeDepartContext';
import MenuDeroulant from './MenuDeroulant';
import { useTranslation } from 'react-i18next';
import { getRoles } from '../api/routes/role';
import { getBureaux } from '../api/routes/bureau';
import { createPersonnel } from '../api/routes/personnel';
import { toast } from 'react-toastify';
import Loading from './Loading';
import AccesParPartie from './AccesParPartie';
import { modulesVersPayload } from '../utils/acces';

function PersonnelModal({ isOpen, onClose, onSaveSuccess }) {
    const { t } = useTranslation();
    const [formData, setFormData] = useState({
        nom_pers: '',
        prenom_pers: '',
        email: '',
        role_id: '',
        first_phone_pers:'',
        bureau_id: '',
    });
    const [Roles, setRoles] = useState([])
    // Accès complet par défaut (comme aujourd'hui) ; limité : seules les parties cochées s'ouvrent.
    const [acces, setAcces] = useState({ limite: false, modules: {} })
    const [Bureaux, setBureaux] = useState([])
    const [load,setLoading] = useState(false)
    const fenetreRef = useRef(null)
    // « Retour » referme la fenêtre (voir GestionRetourFenetres) — et
    // demande confirmation si une saisie est en cours.
    useFermetureParRetour(fenetreRef, onClose)
    const saisieEnCours = isOpen && Object.values(formData).some((v) => String(v || '').trim() !== '')
    useConfirmerDepart(saisieEnCours, {
        titre: t('personnel.quitterSansEnregistrerTitre'),
        message: t('personnel.quitterSansEnregistrerTexte'),
        bloquer: fermeUneFenetreOuQuitte,
    })
    const handleChange = (e) => {
        const { name, value } = e.target;
        setFormData({
            ...formData,
            [name]: value,
        });
    };

   

    function fetchRole() {
        getRoles().then(async function (res) {
            if (res.status === 200) {
                const data = await res.json()
                setRoles(data)
            }
        }).catch(function (err) {
            console.log(err)
        })
    }
    function fetchBureau() {
        getBureaux().then(async function (res) {
            if (res.status === 200) {
                const data = await res.json()
                setBureaux(data)
            }else{
                toast.error(t('personnel.erreurCreationPersonnel'))
            }
        }).catch(function (err) {
            toast.error(t('personnel.erreurCreationPersonnel'))
            console.log(err)
        })
    }

    useEffect(() => {
        fetchRole()
        fetchBureau()
        
        return () => {
            fetchRole()
            fetchBureau()

        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    },[])


    const handleSubmit = async (e) => {
        e.preventDefault();
        if (acces.limite && Object.keys(acces.modules).length === 0) {
            toast.error(t('acces.erreurAucunePartie'))
            return
        }
        try {
            setLoading(true)
            const donnees = acces.limite ? { ...formData, acces_limite: true, acces_modules: modulesVersPayload(acces.modules) } : formData
            const response = await createPersonnel(donnees)
            if (response.status ===201) {
                const data = await response.json()
                toast.success(
                    data.identifiants_envoyes
                        ? t('personnel.personnelCreeIdentifiantsEnvoyes')
                        : t('personnel.personnelCreeEmailEchoue')
                )
                onSaveSuccess(data);
                onClose();
                setLoading(false)
            } else {
                const data = await response.json().catch(() => ({}))
                toast.error(data?.error || t('personnel.erreurCreationPersonnel'))
                setLoading(false)
            }
        } catch (error) {
            console.error('Erreur lors de la sauvegarde du personnel:', error);
            toast.error(t('personnel.erreurCreationPersonnel'))
            setLoading(false)
        }
    };

    if (!isOpen) return null;

    return load?<Loading/>: (
        <div ref={fenetreRef} className="modal modal-open" data-fenetre-historique=''>
            <div className="modal-box">
                <button type="button" onClick={onClose} className="btn btn-sm btn-circle btn-ghost absolute right-2 top-2">✕</button>
                <h2 className="font-bold text-lg">{t('personnel.ajouterTitre')}</h2>
                <form onSubmit={handleSubmit}>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.nom')} <span className="text-red-500">*</span></span>
                        </label>
                        <input
                            type="text"
                            name="nom_pers"
                            value={formData.nom_pers}
                            onChange={handleChange}
                            className="input input-bordered"
                            placeholder={t('personnel.entrerNom')}
                            required
                        />
                    </div>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.prenom')} <span className="text-red-500">*</span></span>
                        </label>
                        <input
                            type="text"
                            name="prenom_pers"
                            value={formData.prenom_pers}
                            onChange={handleChange}
                            className="input input-bordered"
                            placeholder={t('personnel.entrerPrenom')}
                            required
                        />
                    </div>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.email')} <span className="text-red-500">*</span></span>
                        </label>
                        <input
                            type="email"
                            name="email"
                            value={formData.email}
                            onChange={handleChange}
                            className="input input-bordered"
                            placeholder={t('personnel.entrerEmail')}
                            required
                        />
                    </div>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.numeroTelephone')} <span className="text-red-500">*</span></span>
                        </label>
                        <input
                            type="tel"
                            name="first_phone_pers"
                            value={formData.first_phone_pers}
                            onChange={handleChange}
                            className="input input-bordered"
                            placeholder={t('personnel.entrerTelephone')}
                            required
                        />
                    </div>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.role')} <span className="text-red-500">*</span></span>
                        </label>
                        <MenuDeroulant
                            value={formData.role_id}
                            onChange={(v) => handleChange({ target: { name: 'role_id', value: v } })}
                            placeholder={t('personnel.selectionnerRole')}
                            options={Roles.map((role) => ({ value: role?.id, label: role?.nom }))}
                        />
                    </div>
                    <div className="form-control mt-3">
                        <AccesParPartie valeur={acces} onChange={setAcces} />
                    </div>
                    <div className="form-control">
                        <label className="label">
                            <span className="label-text">{t('personnel.bureau')} <span className="text-red-500">*</span></span>
                        </label>
                        <MenuDeroulant
                            value={formData.bureau_id}
                            onChange={(v) => handleChange({ target: { name: 'bureau_id', value: v } })}
                            placeholder={t('personnel.selectionnerBureau')}
                            options={Bureaux.map((bureau) => ({ value: bureau?.id, label: bureau?.name }))}
                        />
                    </div>
                    <div className="modal-action">
                        <button type="button" className="btn" onClick={onClose}>
                            {t('personnel.annuler')}
                        </button>
                        <button type="submit" className="btn text-white hover:bg-primary bg-primary">
                            {t('personnel.sauvegarder')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

export default PersonnelModal;
