import { MoonIcon, SunIcon } from 'lucide-react'
import { toggleColorMode, useIsDark } from '../../lib/color-mode'
import { Button } from '../../ui/button'

/**
 * Switches the "dark" class on <html>. The server cannot know the mode, so
 * both icons are rendered and CSS (the dark: variant) shows the right one;
 * the pressed state follows the class after hydration.
 */
export default function ColorModeToggle() {
  const dark = useIsDark()

  return (
    <Button
      type="button"
      variant="outline"
      size="icon"
      aria-label="Dark mode"
      aria-pressed={dark}
      onClick={toggleColorMode}
    >
      <SunIcon className="dark:hidden" />
      <MoonIcon className="hidden dark:block" />
    </Button>
  )
}
