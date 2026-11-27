import {
  ActivityIcon,
  CheckIcon,
  ChevronsUpDownIcon,
  CircleIcon,
  GlobeIcon,
  MoonIcon,
  PlusIcon,
} from 'lucide-react'
import {

  useEffect,
  useRef,
  useState,
  useSyncExternalStore,
} from 'react'
import { toggleColorMode, useIsDark } from '../../lib/color-mode'
import { ICONS } from '../../lib/nav-icons'
import { NavLink, useNavigatingMenu } from '../../lib/nav-link'
import { Avatar, AvatarFallback } from '../../ui/avatar'
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '../../ui/dropdown-menu'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../ui/sheet'
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
} from '../../ui/sidebar'

interface NavItem {
  id: string
  label: string
  icon: string
  href: string
  aliases?: string[]
  /** Whether htmx may swap the target into #main (false: normal page load). */
  boost?: boolean
}

interface NavGroup {
  id: string
  label: string
  /** Only shown below /{projectsBase}/{slug}; hrefs contain the placeholder. */
  projectScoped: boolean
  items: NavItem[]
}

interface Props {
  brand?: string
  collapsed?: boolean
  currentPath?: string
  homeUrl?: string
  projectsBase?: string
  projects?: { slug: string, name: string, icon?: string | null }[]
  /** Set for users who may create projects: shown when there are none. */
  addProjectUrl?: string
  groups?: NavGroup[]
  user?: { name: string, items: NavItem[] }
  labels: Record<
    | 'toggleSidebar'
    | 'mainNavigation'
    | 'navigation'
    | 'projects'
    | 'switchProject'
    | 'selectProject'
    | 'allProjects'
    | 'noProjects'
    | 'addProject'
    | 'userMenu'
    | 'darkMode'
    | 'close',
    string
  >
}

declare global {
  interface Window {
    htmx?: { process: (element: Element) => void }
  }
}

// Placeholder for the project slug in hrefs, see SidebarNavigation::TOKEN.
const TOKEN = '__project__'

/**
 * Subscribes to one or more events and re-reads a value, so React follows
 * state that lives outside it (the DOM attribute, the URL).
 */
function useExternal<T>(
  subscribe: (notify: () => void) => () => void,
  read: () => T,
  server: T,
): T {
  return useSyncExternalStore(subscribe, read, () => server)
}

/**
 * The sidebar state is `data-sidebar-state` on #app-shell: the page template
 * renders it from the cookie, js/shell.ts changes it. React only reflects it.
 */
function useCollapsed(initial: boolean): boolean {
  return useExternal(
    (notify) => {
      const shell = document.getElementById('app-shell')
      if (!shell) {
        return () => {}
      }
      const observer = new MutationObserver(notify)
      observer.observe(shell, { attributes: true, attributeFilter: ['data-sidebar-state'] })
      return () => observer.disconnect()
    },
    () => document.getElementById('app-shell')?.dataset.sidebarState === 'collapsed',
    initial,
  )
}

/**
 * The current path. htmx pushes the URL after a navigation and fires these
 * events; the island is not re-rendered by the swap, so it listens itself.
 */
function usePathname(initial: string): string {
  return useExternal(
    (notify) => {
      const events = ['htmx:pushedIntoHistory', 'htmx:historyRestore']
      events.forEach(name => document.addEventListener(name, notify))
      window.addEventListener('popstate', notify)
      return () => {
        events.forEach(name => document.removeEventListener(name, notify))
        window.removeEventListener('popstate', notify)
      }
    },
    () => location.pathname,
    initial,
  )
}

function withProject(template: string, slug: string): string {
  return template.replace(TOKEN, encodeURIComponent(slug))
}

/** The slug in /{base}/{slug}/…, if it is a known project. */
function projectFromPath(pathname: string, base: string, projects: Props['projects']): string | null {
  if (!pathname.startsWith(`${base}/`)) {
    return null
  }
  const slug = decodeURIComponent(pathname.slice(base.length + 1).split('/')[0] ?? '')
  return projects?.some(project => project.slug === slug) ? slug : null
}

function initials(name: string): string {
  return name.trim().slice(0, 2).toUpperCase() || '?'
}

export default function AppSidebar({
  brand = 'Sitehealth',
  collapsed: initialCollapsed = false,
  currentPath = '/',
  homeUrl = '/',
  projectsBase = '/projects',
  projects = [],
  addProjectUrl,
  groups = [],
  user,
  labels,
}: Props) {
  const collapsed = useCollapsed(initialCollapsed)
  const pathname = usePathname(currentPath)
  const [mobileOpen, setMobileOpen] = useState(false)

  // The header button in the page template (js/shell.ts) asks for the Sheet.
  useEffect(() => {
    const toggle = () => setMobileOpen(open => !open)
    document.addEventListener('sitehealth:sidebar-toggle-mobile', toggle)
    return () => document.removeEventListener('sitehealth:sidebar-toggle-mobile', toggle)
  }, [])

  // A navigation closes the Sheet: state adjusted during render, not in an
  // effect (https://react.dev/learn/you-might-not-need-an-effect).
  const [sheetPath, setSheetPath] = useState(pathname)
  if (sheetPath !== pathname) {
    setSheetPath(pathname)
    setMobileOpen(false)
  }

  const slug = projectFromPath(pathname, projectsBase, projects)
  const project = projects.find(candidate => candidate.slug === slug)

  const panel = (isCollapsed: boolean) => (
    <Sidebar collapsed={isCollapsed}>
      <SidebarHeader>
        <SidebarMenu>
          <SidebarMenuItem>
            <SidebarMenuButton asChild size="lg" tooltip={brand}>
              <NavLink href={homeUrl}>
                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                  <ActivityIcon className="size-4" />
                </span>
                <span className="truncate text-base font-semibold">{brand}</span>
              </NavLink>
            </SidebarMenuButton>
          </SidebarMenuItem>
          <SidebarMenuItem>
            <ProjectSwitcher
              labels={labels}
              projects={projects}
              project={project}
              pathname={pathname}
              base={projectsBase}
              addProjectUrl={addProjectUrl}
            />
          </SidebarMenuItem>
        </SidebarMenu>
      </SidebarHeader>
      <SidebarContent>
        {groups.filter(group => !group.projectScoped || slug).map(group => (
          <SidebarGroup key={group.id}>
            {group.label && <SidebarGroupLabel>{group.label}</SidebarGroupLabel>}
            <SidebarMenu>
              {group.items.map(item => (
                <NavMenuItem key={item.id} item={item} slug={slug ?? ''} pathname={pathname} />
              ))}
            </SidebarMenu>
          </SidebarGroup>
        ))}
      </SidebarContent>
      {user && (
        <SidebarFooter>
          <UserMenu user={user} labels={labels} />
        </SidebarFooter>
      )}
    </Sidebar>
  )

  return (
    <>
      <nav aria-label={labels.mainNavigation} className="h-full">
        {panel(collapsed)}
      </nav>
      <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
        <SheetContent
          side="left"
          className="w-72 gap-0 bg-sidebar p-0 text-sidebar-foreground"
          closeLabel={labels.close}
          aria-describedby={undefined}
        >
          <SheetHeader className="sr-only">
            <SheetTitle>{labels.navigation}</SheetTitle>
            <SheetDescription>{labels.mainNavigation}</SheetDescription>
          </SheetHeader>
          <nav aria-label={labels.mainNavigation} className="h-full">
            {panel(false)}
          </nav>
        </SheetContent>
      </Sheet>
    </>
  )
}

function NavMenuItem({
  item,
  slug,
  pathname,
}: {
  item: NavItem
  slug: string
  pathname: string
}) {
  const Icon = ICONS[item.icon] ?? CircleIcon
  const href = withProject(item.href, slug)
  const active
    = pathname === href || (item.aliases ?? []).some(alias => pathname === withProject(alias, slug))
  return (
    <SidebarMenuItem>
      <SidebarMenuButton asChild isActive={active} tooltip={item.label}>
        <NavLink href={href} aria-current={active ? 'page' : undefined}>
          <Icon />
          <span>{item.label}</span>
        </NavLink>
      </SidebarMenuButton>
    </SidebarMenuItem>
  )
}

/** The project's favicon (a local copy); the globe without one or if it fails to load. */
function ProjectIcon({ src }: { src?: string | null }) {
  const [failedSrc, setFailedSrc] = useState<string | null>(null)
  const imgRef = useRef<HTMLImageElement>(null)
  // Under SSR the image can fail before hydration, so onError never fires.
  useEffect(() => {
    if (src && imgRef.current?.complete && imgRef.current.naturalWidth === 0) {
      setFailedSrc(src)
    }
  }, [src])
  return src && src !== failedSrc
    ? <img ref={imgRef} src={src} alt="" width={16} height={16} className="size-4 rounded-sm" onError={() => setFailedSrc(src)} />
    : <GlobeIcon className="size-4" />
}

/**
 * Lists the projects; choosing one opens the same section of that project.
 * Menu content is portaled to <body>, outside the boosted shell, so its links
 * are NavLinks.
 */
function ProjectSwitcher({
  labels,
  projects,
  project,
  pathname,
  base,
  addProjectUrl,
}: {
  labels: Props['labels']
  projects: NonNullable<Props['projects']>
  project: { slug: string, name: string, icon?: string | null } | undefined
  pathname: string
  base: string
  addProjectUrl?: string
}) {
  // "/projects/demo/pages" -> "/pages"; outside a project (or on the
  // overview) open the dashboard.
  const section = project
    ? pathname.slice(`${base}/${encodeURIComponent(project.slug)}`.length)
    : ''
  const target = (slug: string) =>
    `${base}/${encodeURIComponent(slug)}${section === '' ? '/dashboard' : section}`

  const { menuProps, contentProps, linkProps } = useNavigatingMenu()

  return (
    <DropdownMenu {...menuProps}>
      <DropdownMenuTrigger asChild>
        <SidebarMenuButton size="lg" aria-label={labels.switchProject} tooltip={labels.switchProject}>
          <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-sidebar-accent text-sidebar-accent-foreground">
            <ProjectIcon src={project?.icon} />
          </span>
          <span className="truncate font-medium">{project?.name ?? labels.selectProject}</span>
          <ChevronsUpDownIcon className="ml-auto size-4" />
        </SidebarMenuButton>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="min-w-56" {...contentProps}>
        <DropdownMenuLabel className="text-xs text-muted-foreground">
          {labels.projects}
        </DropdownMenuLabel>
        {projects.length === 0 && (addProjectUrl
          ? (
              <DropdownMenuItem asChild>
                <NavLink {...linkProps} href={addProjectUrl}>
                  <PlusIcon aria-hidden="true" />
                  {labels.addProject}
                </NavLink>
              </DropdownMenuItem>
            )
          : <DropdownMenuItem disabled>{labels.noProjects}</DropdownMenuItem>)}
        {projects.map(candidate => (
          <DropdownMenuItem key={candidate.slug} asChild>
            <NavLink
              {...linkProps}
              href={target(candidate.slug)}
              aria-current={candidate.slug === project?.slug ? 'true' : undefined}
            >
              <ProjectIcon src={candidate.icon} />
              <span className="truncate">{candidate.name}</span>
              {candidate.slug === project?.slug && <CheckIcon className="ml-auto" />}
            </NavLink>
          </DropdownMenuItem>
        ))}
        <DropdownMenuSeparator />
        <DropdownMenuItem asChild>
          <NavLink {...linkProps} href={base}>{labels.allProjects}</NavLink>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

function UserMenu({
  user,
  labels,
}: {
  user: NonNullable<Props['user']>
  labels: Props['labels']
}) {
  const dark = useIsDark() ?? false
  const { menuProps, contentProps, linkProps } = useNavigatingMenu()
  // The last link of the account menu (Log out) is set apart; the color mode
  // toggle sits between the other links and it.
  const items = user.items.slice(0, -1)
  const last = user.items.at(-1)
  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <DropdownMenu {...menuProps}>
          <DropdownMenuTrigger asChild>
            <SidebarMenuButton size="lg" aria-label={labels.userMenu} tooltip={user.name}>
              <Avatar className="size-8 rounded-lg">
                <AvatarFallback className="rounded-lg">{initials(user.name)}</AvatarFallback>
              </Avatar>
              <span className="truncate font-medium">{user.name}</span>
              <ChevronsUpDownIcon className="ml-auto size-4" />
            </SidebarMenuButton>
          </DropdownMenuTrigger>
          <DropdownMenuContent side="top" align="start" className="min-w-56" {...contentProps}>
            <DropdownMenuLabel className="truncate font-normal">{user.name}</DropdownMenuLabel>
            <DropdownMenuSeparator />
            {items.map(item => (
              <UserMenuItem key={item.id} item={item} linkProps={linkProps} />
            ))}
            <DropdownMenuCheckboxItem
              checked={dark}
              onCheckedChange={toggleColorMode}
            >
              <MoonIcon className="size-4" />
              {labels.darkMode}
            </DropdownMenuCheckboxItem>
            {last && (
              <>
                <DropdownMenuSeparator />
                <UserMenuItem item={last} linkProps={linkProps} />
              </>
            )}
          </DropdownMenuContent>
        </DropdownMenu>
      </SidebarMenuItem>
    </SidebarMenu>
  )
}

function UserMenuItem({ item, linkProps }: { item: NavItem, linkProps: ComponentProps<typeof NavLink> }) {
  const Icon = ICONS[item.icon] ?? CircleIcon
  const boost = item.boost !== false
  return (
    <DropdownMenuItem asChild>
      <NavLink {...(boost ? linkProps : {})} boost={boost} href={item.href}>
        <Icon />
        {item.label}
      </NavLink>
    </DropdownMenuItem>
  )
}
