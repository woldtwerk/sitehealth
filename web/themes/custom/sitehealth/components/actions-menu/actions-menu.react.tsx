import {
  ChevronDownIcon,
  CopyIcon,
  PencilIcon,
  Settings2Icon,
  ShareIcon,
  Trash2Icon,
} from 'lucide-react'
import { useId, useState } from 'react'
import { Button } from '../../ui/button'
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuShortcut,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from '../../ui/dropdown-menu'
import { Input } from '../../ui/input'
import { Label } from '../../ui/label'
import { Popover, PopoverContent, PopoverTrigger } from '../../ui/popover'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '../../ui/tooltip'

interface Props {
  label?: string
}

/**
 * A dropdown menu whose trigger also has a tooltip, and a popover next to
 * it. TooltipProvider sits inside the island: React context does not cross
 * islands, every island is a root of its own.
 */
export default function ActionsMenu({ label = 'Actions' }: Props) {
  const [showGrid, setShowGrid] = useState(true)
  const [showRulers, setShowRulers] = useState(false)
  const [density, setDensity] = useState('comfortable')
  const [lastAction, setLastAction] = useState('none')
  const filterId = useId()

  return (
    <TooltipProvider>
      <div className="grid gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <DropdownMenu>
            <Tooltip>
              <TooltipTrigger asChild>
                <DropdownMenuTrigger asChild>
                  <Button variant="outline">
                    {label}
                    <ChevronDownIcon />
                  </Button>
                </DropdownMenuTrigger>
              </TooltipTrigger>
              <TooltipContent>Open the actions menu</TooltipContent>
            </Tooltip>
            <DropdownMenuContent className="w-56" align="start">
              <DropdownMenuLabel>Document</DropdownMenuLabel>
              <DropdownMenuGroup>
                <DropdownMenuItem onSelect={() => setLastAction('edit')}>
                  <PencilIcon />
                  Edit
                  <DropdownMenuShortcut>⌘E</DropdownMenuShortcut>
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setLastAction('duplicate')}>
                  <CopyIcon />
                  Duplicate
                  <DropdownMenuShortcut>⌘D</DropdownMenuShortcut>
                </DropdownMenuItem>
                <DropdownMenuSub>
                  <DropdownMenuSubTrigger>
                    <ShareIcon />
                    Share
                  </DropdownMenuSubTrigger>
                  <DropdownMenuSubContent>
                    <DropdownMenuItem onSelect={() => setLastAction('share by email')}>
                      Email
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setLastAction('copy link')}>
                      Copy link
                    </DropdownMenuItem>
                  </DropdownMenuSubContent>
                </DropdownMenuSub>
              </DropdownMenuGroup>
              <DropdownMenuSeparator />
              <DropdownMenuLabel>View</DropdownMenuLabel>
              <DropdownMenuCheckboxItem checked={showGrid} onCheckedChange={setShowGrid}>
                Show grid
              </DropdownMenuCheckboxItem>
              <DropdownMenuCheckboxItem checked={showRulers} onCheckedChange={setShowRulers}>
                Show rulers
              </DropdownMenuCheckboxItem>
              <DropdownMenuSeparator />
              <DropdownMenuLabel>Density</DropdownMenuLabel>
              <DropdownMenuRadioGroup value={density} onValueChange={setDensity}>
                <DropdownMenuRadioItem value="compact">Compact</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="comfortable">Comfortable</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="spacious">Spacious</DropdownMenuRadioItem>
              </DropdownMenuRadioGroup>
              <DropdownMenuSeparator />
              <DropdownMenuItem variant="destructive" onSelect={() => setLastAction('delete')}>
                <Trash2Icon />
                Delete
                <DropdownMenuShortcut>⌫</DropdownMenuShortcut>
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          <Popover>
            <PopoverTrigger asChild>
              <Button variant="ghost" size="icon" aria-label="Filter">
                <Settings2Icon />
              </Button>
            </PopoverTrigger>
            <PopoverContent className="grid w-64 gap-2">
              <Label htmlFor={filterId}>Filter</Label>
              <Input id={filterId} placeholder="Type to filter" />
            </PopoverContent>
          </Popover>
        </div>
        <p className="text-sm text-muted-foreground">
          Grid:
          {' '}
          {showGrid ? 'on' : 'off'}
          {' '}
          · Rulers:
          {' '}
          {showRulers ? 'on' : 'off'}
          {' '}
          · Density:
          {' '}
          {density}
          {' '}
          · Last action:
          {' '}
          {lastAction}
        </p>
      </div>
    </TooltipProvider>
  )
}
