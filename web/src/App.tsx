import { lazy, Suspense } from 'react';
import { HashRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { SessionProvider, RequireRole } from './data/session';
import Shell from './components/Shell';
import Landing from './pages/Landing';
import { PageSkeleton } from './components/Skeleton';
import { IS_DEMO } from './config/site';

// Agent-owned pages (see docs/BUILD-SPEC.md section 7). Each file has a default export.
const Login = lazy(() => import('./pages/auth/Login'));
const Signup = lazy(() => import('./pages/auth/Signup'));
const Dashboard = lazy(() => import('./pages/client/Dashboard'));
const Book = lazy(() => import('./pages/client/Book'));
const MyBookings = lazy(() => import('./pages/client/Bookings'));
const Packs = lazy(() => import('./pages/client/Packs'));
const Membership = lazy(() => import('./pages/client/Membership'));
const DemoCheckout = lazy(() => import('./pages/client/DemoCheckout'));
const AdminMembers = lazy(() => import('./pages/admin/AdminMembers'));
const AdminHome = lazy(() => import('./pages/admin/AdminHome'));
const AdminClients = lazy(() => import('./pages/admin/AdminClients'));
const AdminClient = lazy(() => import('./pages/admin/AdminClient'));
const AdminCalendar = lazy(() => import('./pages/admin/AdminCalendar'));
const AdminConnector = lazy(() => import('./pages/admin/AdminConnector'));
// Demo only: the live build must not contain this sales page for the owner.
const GoLive = IS_DEMO ? lazy(() => import('./pages/GoLive')) : null;

const Loading = () => <PageSkeleton />;

/** The server's return route sends the browser to /#/packs?payment=... : keep the query when moving to the real route. */
function Forward({ to }: { to: string }) {
  const { search } = useLocation();
  return <Navigate to={`${to}${search}`} replace />;
}

export default function App() {
  return (
    <HashRouter>
      <SessionProvider>
        <Shell>
          <Suspense fallback={<Loading />}>
            <Routes>
              <Route path="/" element={<Landing />} />
              <Route path="/login" element={<Login />} />
              <Route path="/signup" element={<Signup />} />
              {/* A pitch to the owner: the demo only. */}
              {GoLive && <Route path="/go-live" element={<GoLive />} />}
              <Route path="/app" element={<RequireRole role="client"><Dashboard /></RequireRole>} />
              <Route path="/app/book" element={<RequireRole role="client"><Book /></RequireRole>} />
              <Route path="/app/bookings" element={<RequireRole role="client"><MyBookings /></RequireRole>} />
              <Route path="/app/packs" element={<RequireRole role="client"><Packs /></RequireRole>} />
              <Route path="/app/membership" element={<RequireRole role="client"><Membership /></RequireRole>} />
              <Route path="/packs" element={<Forward to="/app/packs" />} />
              <Route path="/membership" element={<Forward to="/app/membership" />} />
              <Route path="/demo-checkout/:reference" element={<RequireRole role="client"><DemoCheckout /></RequireRole>} />
              <Route path="/admin" element={<RequireRole role="owner"><AdminHome /></RequireRole>} />
              <Route path="/admin/clients" element={<RequireRole role="owner"><AdminClients /></RequireRole>} />
              <Route path="/admin/clients/:id" element={<RequireRole role="owner"><AdminClient /></RequireRole>} />
              <Route path="/admin/members" element={<RequireRole role="owner"><AdminMembers /></RequireRole>} />
              <Route path="/admin/calendar" element={<RequireRole role="owner"><AdminCalendar /></RequireRole>} />
              <Route path="/admin/chatgpt" element={<RequireRole role="owner"><AdminConnector /></RequireRole>} />
              <Route path="*" element={<Landing />} />
            </Routes>
          </Suspense>
        </Shell>
      </SessionProvider>
    </HashRouter>
  );
}
