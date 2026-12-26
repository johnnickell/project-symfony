import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { createRoot } from 'react-dom/client';
import {
  ActivationJourney, InvitationPage, InviteSuperAdminPage, InviteUserPage, LoginPage,
  OwnedSessionsPage, PasswordChangePage, PermissionsPage, ResetCompletionJourney,
  ResetRequestJourney, RolesPage, UsersPage, createAccountSession, evaluateAccess,
  takeActivation, takeReset, useAccountSession, useAuthority, useAuthorityPresentation,
  type AccessRequirement, type AccountSession, type AdministrationNotice, type ApiConfiguration, type CatalogRole,
} from '@fight-systems/react-foundation/account';
import {
  BrandProvider, Button, ContentPanel, ContentState, PageHeading, ShellLayout,
  ThemePreferenceStore, browserThemeEnvironment,
} from '@fight-systems/react-foundation/controls';
import { WorkspaceFrame, type WorkspaceLink } from './workspace-frame';
import fightMarkDark from '../vendor/johnnickell/fight-common/docs/assets/identity/fight-mark-one-color-dark.svg';
import fightMarkLight from '../vendor/johnnickell/fight-common/docs/assets/identity/fight-mark-one-color-light.svg';
import '@fight-systems/react-foundation/styles.css';
import './brand.css';

const runtime: ApiConfiguration = { schemaVersion: 2, apiBasePath: '/api/v1' };
const auth: AccessRequirement = { kind: 'authenticated' };
const permissions = (...all: string[]): AccessRequirement => ({ kind: 'permissions', all });
const readRoleMembership = permissions('READ_ROLES', 'READ_PERMISSIONS');
type RoleOutcome = {
  notice: AdministrationNotice;
  current: () => boolean;
  membership?: { address: string; role?: CatalogRole };
};
const newSession = () => createAccountSession(runtime, () => ({ clear() {}, dispose() {} }));
const theme = new ThemePreferenceStore(browserThemeEnvironment());
const userId = '[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}';
const userPath = new RegExp(`^/admin/users/(${userId})$`);
const invitationPath = new RegExp(`^/admin/invitations/(${userId})$`);
const navigation = [
  { label: 'Workspace', routes: [
    ['/', 'Overview', auth, 'dashboard'],
  ] },
  { label: 'Security', routes: [
    ['/account', 'Account', auth, 'shield'],
    ['/account/password', 'Change password', auth, 'key'],
    ['/account/sessions', 'Sessions', permissions('READ_OWN_SESSIONS'), 'sessions'],
  ] },
  { label: 'Administration', routes: [
    ['/admin/users', 'Users', permissions('READ_USERS'), 'users'],
    ['/admin/roles', 'Roles', permissions('READ_ROLES'), 'roles'],
    ['/admin/permissions', 'Permissions', permissions('READ_PERMISSIONS'), 'permissions'],
    ['/admin/invite', 'Invite user', permissions('INVITE_USERS'), 'invite'],
    ['/admin/invite-super-admin', 'Invite Super Admin', permissions('INVITE_USERS', 'ASSIGN_SUPER_ADMIN'), 'elevatedInvite'],
  ] },
] as const satisfies readonly { label: string; routes: readonly (readonly [string, string, AccessRequirement, WorkspaceLink['icon']])[] }[];
const routes = navigation.flatMap(({ routes }) => [...routes]);

function hostSearch() {
  // Keep host options, but don't move one catalog's page, sort or disabled search into another screen.
  const query = new URLSearchParams(location.search);
  for (const key of ['page', 'per_page', 'sort', 'order', 'search', 'filters']) query.delete(key);
  return query.size ? `?${query}` : '';
}

function Workspace({ email }: { email?: string }) {
  return <>
    <PageHeading>Symfony account workspace</PageHeading>
    <ContentPanel title="Your local workspace">
      <p>Manage your sign-in, review your sessions, or administer access if your permissions allow it.</p>
      {email ? <p>Signed in as <strong>{email}</strong>.</p> : <a href={`/login${hostSearch()}`}>Sign in to your account</a>}
    </ContentPanel>
  </>;
}

function Screen({ path, session }: { path: string; session: AccountSession }) {
  const { authority: cache, coordinator, schemas } = session;
  const state = useAuthority(cache);
  const progress = useSyncExternalStore(coordinator.subscribe, coordinator.getSnapshot);
  const authenticated = state.status === 'authenticated';
  const presentation = useAuthorityPresentation(cache);
  const refreshing = state.status === 'loading' || state.status === 'stale';
  const listed = routes.find(([href]) => href === path);
  const detail = userPath.exec(path)?.[1];
  const invitation = invitationPath.exec(path)?.[1];
  const requirement = listed?.[2] ?? (detail || invitation ? permissions('READ_USERS') : undefined);
  const allowed = (access: AccessRequirement) => evaluateAccess(state, [access]) === 'allowed';
  const [signingOut, setSigningOut] = useState(false);
  const [administrationNotice, setAdministrationNotice] = useState<AdministrationNotice>();
  const [roleOutcome, setRoleOutcome] = useState<RoleOutcome>();
  const [applyPending, setApplyPending] = useState(false);
  const applying = useRef(false);
  const retireReinspection = useCallback(() => setRoleOutcome(outcome => outcome?.membership?.role
    ? { ...outcome, membership: { address: outcome.membership.address } } : outcome), []);
  useEffect(() => {
    if (path !== '/admin/roles') return;
    window.addEventListener('popstate', retireReinspection);
    return () => window.removeEventListener('popstate', retireReinspection);
  }, [path, retireReinspection]);
  const beginPermissionApply = (current: () => boolean) => {
    if (applying.current || !current()) return;
    applying.current = true;
    setApplyPending(true);
    setRoleOutcome(undefined);
    const address = location.href;
    return (notice?: AdministrationNotice, role?: CatalogRole) => {
      applying.current = false;
      setApplyPending(false);
      if (notice && current()) setRoleOutcome({ notice, current, membership: { address, role } });
    };
  };
  // A refresh may unmount RolesPage. Only the same document visit with fresh authority may reopen its panel.
  const visibleRoleOutcome = roleOutcome?.current() && allowed(roleOutcome.membership
    ? readRoleMembership : permissions('READ_ROLES')) ? roleOutcome : undefined;
  const membership = visibleRoleOutcome?.membership;
  const signOut = () => {
    setSigningOut(true);
    void coordinator.logout().finally(() => setSigningOut(false));
  };

  let page;
  if (path === '/login' && !authenticated) {
    page = progress.status === 'unknown' || progress.status === 'restoring'
      ? <p role="status">Checking your session…</p>
      : <LoginPage service={coordinator} schemas={schemas} onAuthenticated={() => location.replace(`/account${hostSearch()}`)} />;
  } else if (path === '/' || (path === '/login' && authenticated)) {
    page = <Workspace email={authenticated ? state.principal.email : undefined} />;
  } else if (!requirement) {
    page = <ContentState kind="error" title="Page not found" message="Use the application navigation to choose a page." />;
  } else if (!allowed(requirement) && !(refreshing && evaluateAccess(presentation, [requirement]) === 'allowed')) {
    if (progress.status === 'restoring' || ['unknown', 'loading', 'stale'].includes(state.status)) {
      page = <p role="status">Checking your session…</p>;
    } else if (state.status === 'anonymous' || state.status === 'terminal') {
      page = <p><a href={`/login${hostSearch()}`}>Sign in</a> to continue.</p>;
    } else if (authenticated) {
      page = <ContentState kind="error" title="Access denied" message="Your account does not have access to this page." />;
    } else {
      page = <ContentPanel title="Session unavailable" actions={<Button onClick={() => void coordinator.restore()}>Try again</Button>}>
        <p>Your current permissions could not be verified.</p>
      </ContentPanel>;
    }
  } else if (invitation) {
    page = <InvitationPage userId={invitation} service={session.invitations} cache={cache} />;
  } else if (path === '/admin/users' || detail) {
    const list = `/admin/users${location.search}`;
    page = <UsersPage service={session.users} cache={cache} administration={session.userAdministration}
      notice={administrationNotice} onOutcome={setAdministrationNotice}
      detailId={detail} detailHref={id => `/admin/users/${id}${location.search}`} backHref={list}
      onOpenDetail={id => location.assign(`/admin/users/${id}${location.search}`)} onCloseDetail={() => location.assign(list)} />;
  } else {
    switch (path) {
      case '/account': page = <Workspace email={authenticated ? state.principal.email : undefined} />; break;
      case '/account/password': page = <PasswordChangePage service={session.passwordChange} schemas={schemas} />; break;
      case '/account/sessions': page = <OwnedSessionsPage service={session.sessions} cache={cache} logout={signOut} />; break;
      case '/admin/roles': page = <RolesPage cache={cache} catalog={session.authorityCatalog} mutations={session.customRoles}
        notice={visibleRoleOutcome?.notice} applyPending={applyPending} beginPermissionApply={beginPermissionApply}
        reinspectRole={membership?.address === location.href ? membership.role : undefined} onReinspect={retireReinspection}
        onOutcome={notice => setRoleOutcome({ notice, current: cache.captureAuthenticationContext() })} />; break;
      case '/admin/permissions': page = <PermissionsPage cache={cache} catalog={session.authorityCatalog} />; break;
      case '/admin/invite': page = <InviteUserPage cache={cache} service={session.invitationIssuance} />; break;
      case '/admin/invite-super-admin': page = <InviteSuperAdminPage cache={cache} service={session.invitationIssuance} />; break;
    }
  }
  const content = <>
    {progress.signOutUnconfirmed && <p role="alert">This tab signed out, but could not confirm sign-out with the server.</p>}
    {page}
  </>;
  if (presentation.status !== 'authenticated' || (!authenticated && !refreshing)) {
    return <ShellLayout theme={theme} publicJourney={path === '/login'}>{content}</ShellLayout>;
  }
  const search = hostSearch();
  const groups = navigation.map(({ label, routes }) => ({
    label,
    links: routes.filter(([, , access]) => allowed(access)).map(([href, label, , icon]): WorkspaceLink => ({
      href: href + search, label, icon,
      accountShortcut: href === '/account' || href === '/account/sessions',
      active: href === path ? 'page' : href === '/admin/users' && (detail || invitation) ? 'location' : undefined,
    })),
  }));
  return <WorkspaceFrame groups={groups} home={`/${search}`} email={presentation.principal.email} theme={theme}
    canNavigate={href => {
      const destination = routes.find(([route]) => route === href);
      return !!destination && evaluateAccess(cache.getSnapshot(), [destination[2]]) === 'allowed';
    }} signingOut={signingOut} onSignOut={signOut}>
    {content}
  </WorkspaceFrame>;
}

function CredentialPage({ path }: { path: string }) {
  const [activation] = useState(() => path === '/activate' ? takeActivation(window) : undefined);
  const [reset] = useState(() => path === '/reset-password/complete' ? takeReset(window) : undefined);
  const [discarded, setDiscarded] = useState(false);
  useEffect(() => {
    const discard = () => {
      activation?.clear();
      reset?.clear();
      setDiscarded(true);
    };
    window.addEventListener('symfony:credential-discarded', discard);
    return () => window.removeEventListener('symfony:credential-discarded', discard);
  }, [activation, reset]);
  if (discarded) return <ContentState kind="error" title="Private link cleared" message="Open the original link in a new tab." />;
  if (activation) return <ActivationJourney runtime={runtime} credential={activation} />;
  if (reset) return <ResetCompletionJourney runtime={runtime} credential={reset} />;
  return <ResetRequestJourney runtime={runtime} />;
}

function AccountWorkspace({ path }: { path: string }) {
  const { session, retired } = useAccountSession(newSession);
  useEffect(() => {
    if (session) void session.coordinator.restore();
  }, [session]);
  if (session && !retired) return <Screen path={path} session={session} />;
  return <ShellLayout theme={theme} publicJourney={path === '/login'}>
    {retired ? <p><a href={path + location.search}>Reload this page</a> to resume securely.</p>
      : <p role="status">Starting the workspace…</p>}
  </ShellLayout>;
}

function WorkspaceBrand({ name, children }: { name: string; children: React.ReactNode }) {
  const { effective } = useSyncExternalStore(theme.subscribe, theme.getSnapshot);
  return <BrandProvider brand={{
    name,
    logo: { src: effective === 'dark' ? fightMarkDark : fightMarkLight, alt: 'Fight logo' },
  }}>{children}</BrandProvider>;
}

const mount = document.getElementById('account-app');
if (mount instanceof HTMLElement) {
  const path = location.pathname;
  const publicJourney = ['/activate', '/reset-password', '/reset-password/complete'].includes(path);
  if (!publicJourney) {
    window.addEventListener('pageshow', event => {
      if (event.persisted) location.reload();
    });
  }
  createRoot(mount).render(<WorkspaceBrand name={mount.dataset.brand ?? 'Fight Symfony Starter'}>
    {publicJourney ? <ShellLayout theme={theme} publicJourney><CredentialPage path={path} /></ShellLayout>
      : <AccountWorkspace path={path} />}
  </WorkspaceBrand>);
}
