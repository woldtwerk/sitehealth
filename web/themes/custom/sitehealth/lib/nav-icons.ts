import type { ComponentType } from 'react'
import {
  AccessibilityIcon,
  FileTextIcon,
  FolderKanbanIcon,
  HistoryIcon,
  LayoutDashboardIcon,
  LogOutIcon,
  SettingsIcon,
  UnlinkIcon,
  UserRoundIcon,
  WrenchIcon,
} from 'lucide-react'

/**
 * Lucide icon names of Drupal menu links (`metadata.icon` in
 * sitehealth_ui.links.menu.yml, or MenuBuilder::ICONS for core's account
 * links) to components. Only icons that are used are imported: `import * as
 * icons` would pull in the whole library. An unknown name shows a circle.
 */
export const ICONS: Record<string, ComponentType<{ className?: string }>> = {
  'accessibility': AccessibilityIcon,
  'file-text': FileTextIcon,
  'folder-kanban': FolderKanbanIcon,
  'history': HistoryIcon,
  'layout-dashboard': LayoutDashboardIcon,
  'log-out': LogOutIcon,
  'settings': SettingsIcon,
  'unlink': UnlinkIcon,
  'user': UserRoundIcon,
  'wrench': WrenchIcon,
}
