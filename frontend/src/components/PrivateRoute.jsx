import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useAuthStatus } from '../hooks/useAuthStatus'
import Loading from './Loading'
import { accesDe, cheminAutorise } from '../utils/acces'

// Retient la page demandée (ex. le document d'une notification cliquée alors
// qu'aucun onglet HIS n'était ouvert) pour y revenir une fois reconnecté —
// voir Login.jsx. Sans ça, on atterrissait sur le tableau de bord et le lien
// de la notification était perdu.
const PrivateRoute = () => {
  const { loggedIn, checkingStatus } = useAuthStatus()
  const location = useLocation()
  if (checkingStatus) {
    return <Loading />
  }
  if (!loggedIn) {
    return <Navigate to='/login' replace state={{ depuis: location.pathname + location.search }} />
  }
  // Compte à accès limité : une partie qui ne lui est pas accordée ramène au
  // tableau de bord (le serveur la refuse de toute façon — voir utils/acces.js).
  const user = JSON.parse(sessionStorage.getItem('user') || '{}')
  if (!cheminAutorise(accesDe(user), location.pathname)) {
    return <Navigate to='/' replace />
  }
  return <Outlet />
}

export default PrivateRoute
