import { useEffect, useLayoutEffect, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import {
  BrandLink, Button, PresentationIcon, ThemeSelector, useBrand,
  type PresentationIconName, type ThemePreferenceStore,
} from '@fight-systems/react-foundation/controls';

const narrowWorkspace = '(max-width: 860px)';

export type WorkspaceLink = {
  href: string;
  label: string;
  icon: PresentationIconName;
  active?: 'page' | 'location';
  accountShortcut?: boolean;
};

type WorkspaceFrameProps = {
  groups: { label: string; links: WorkspaceLink[] }[];
  home: string;
  theme: ThemePreferenceStore;
  email: string;
  signingOut: boolean;
  canNavigate: (href: string) => boolean;
  onSignOut: () => void;
  children: ReactNode;
};

export function WorkspaceFrame({ groups, home, theme, email, signingOut, canNavigate, onSignOut, children }: WorkspaceFrameProps) {
  const brand = useBrand();
  const [narrow, setNarrow] = useState(() => matchMedia(narrowWorkspace).matches);
  const [wideOpen, setWideOpen] = useState(true);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const opener = useRef<HTMLButtonElement>(null);
  const closer = useRef<HTMLButtonElement>(null);
  const rail = useRef<HTMLElement>(null);
  const drawer = useRef<HTMLDialogElement>(null);
  const transferFocus = useRef(false);

  useEffect(() => {
    const media = matchMedia(narrowWorkspace);
    const resize = () => {
      const focus = document.activeElement;
      transferFocus.current = focus === opener.current || !!rail.current?.contains(focus) || !!drawer.current?.contains(focus);
      drawer.current?.close();
      setDrawerOpen(false);
      setWideOpen(true);
      setNarrow(media.matches);
    };
    media.addEventListener('change', resize);
    return () => media.removeEventListener('change', resize);
  }, []);
  useLayoutEffect(() => {
    if (!transferFocus.current) return;
    transferFocus.current = false;
    (narrow || !wideOpen ? opener : closer).current?.focus();
  }, [narrow, wideOpen]);

  const toggleWide = () => {
    transferFocus.current = true;
    setWideOpen(!wideOpen);
  };
  const guardLink = (event: MouseEvent<HTMLAnchorElement>) => {
    if (!canNavigate(event.currentTarget.pathname)) event.preventDefault();
  };
  const railContents = <>
    <div className="workspace-rail-head">
      <BrandLink brand={brand} href={home} />
      <button type="button" ref={closer} className="workspace-icon-button" aria-label="Close navigation"
        onClick={() => narrow ? drawer.current?.close() : toggleWide()}>
        <PresentationIcon name="collapse" />
      </button>
    </div>
    <nav aria-label="Primary">
      {groups.filter(group => group.links.length).map(group => <details key={group.label} open>
        <summary>{group.label}</summary>
        <ul>{group.links.map(link => <li key={link.href}>
          <a href={link.href} aria-current={link.active} onClick={guardLink}>
            <PresentationIcon name={link.icon} />{link.label}
          </a>
        </li>)}</ul>
      </details>)}
    </nav>
  </>;

  return <div className={`workspace-frame${!narrow && wideOpen ? ' workspace-with-rail' : ''}`}>
    <a className="skip-link" href="#main-content">Skip to content</a>
    {!narrow && wideOpen && <aside ref={rail} id="workspace-navigation" className="workspace-rail" onKeyDown={event => {
      if (event.key === 'Escape') toggleWide();
    }}>{railContents}</aside>}
    {narrow && <dialog ref={drawer} id="workspace-navigation" className="workspace-rail workspace-drawer"
      aria-label="Application navigation" onClose={() => {
        setDrawerOpen(false);
        opener.current?.focus();
      }} onClick={event => {
        if (event.target === event.currentTarget) event.currentTarget.close();
      }} onKeyDown={event => {
        if (event.key !== 'Tab') return;
        const items = [...event.currentTarget.querySelectorAll<HTMLElement>('.workspace-rail-head a, button, summary, details[open] a')];
        const edge = event.shiftKey ? items[0] : items.at(-1);
        if (document.activeElement === edge) {
          event.preventDefault();
          (event.shiftKey ? items.at(-1) : items[0])?.focus();
        }
      }}>
      <div>{railContents}</div>
    </dialog>}
    <div className="workspace-body">
      <header className="workspace-header" aria-label="Application utilities">
        <button type="button" ref={opener} hidden={!narrow && wideOpen} className="workspace-icon-button"
          aria-label="Open navigation" aria-expanded={narrow ? drawerOpen : false}
          aria-controls={narrow || wideOpen ? 'workspace-navigation' : undefined} onClick={() => {
            if (narrow) {
              drawer.current?.showModal();
              setDrawerOpen(true);
              closer.current?.focus();
            } else toggleWide();
          }}>
          <PresentationIcon name="expand" />
        </button>
        <BrandLink brand={brand} href={home} />
        <details className="workspace-account" onBlur={event => {
          if (!event.currentTarget.contains(event.relatedTarget)) event.currentTarget.open = false;
        }} onKeyDown={event => {
          if (event.key === 'Escape' && event.currentTarget.open) {
            event.currentTarget.open = false;
            event.currentTarget.querySelector('summary')?.focus();
          }
        }}>
          <summary className="workspace-icon-button" aria-label="User menu"><PresentationIcon name="user" /></summary>
          <div className="workspace-account-panel">
            <p>{email}</p>
            {groups.flatMap(group => group.links).filter(link => link.accountShortcut)
              .map(link => <a key={link.href} href={link.href} onClick={guardLink}>
                <PresentationIcon name={link.icon} />{link.label}
              </a>)}
            <ThemeSelector theme={theme} compact />
            <Button className="btn btn-outline-secondary" onClick={onSignOut} busy={signingOut}>
              <PresentationIcon name="logout" /> Sign out
            </Button>
          </div>
        </details>
      </header>
      <main id="main-content" tabIndex={-1} className="workspace-content">{children}</main>
      <footer className="workspace-footer">{brand.name}</footer>
    </div>
  </div>;
}
