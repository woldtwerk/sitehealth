import type { FormEvent, ReactNode } from 'react'
import { useId, useState } from 'react'
import { Button } from '../../ui/button'
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '../../ui/dialog'
import { Input } from '../../ui/input'
import { Label } from '../../ui/label'

interface Props {
  trigger_label?: string
  title?: string
  children?: ReactNode
}

/**
 * A dialog with a signup form. Radix renders the dialog in a portal at the
 * end of <body>, traps focus and closes on Esc; the input ids come from
 * useId(), unique per island through its identifierPrefix.
 */
export default function SignupDialog({
  trigger_label = 'Sign up',
  title = 'Join the newsletter',
  children,
}: Props) {
  const [open, setOpen] = useState(false)
  const [name, setName] = useState('')
  const [thanked, setThanked] = useState<string | null>(null)
  const nameId = useId()
  const emailId = useId()

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setThanked(name)
    setOpen(false)
  }

  return (
    <div className="flex flex-wrap items-center gap-3">
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogTrigger asChild>
          <Button>{trigger_label}</Button>
        </DialogTrigger>
        <DialogContent className="sm:max-w-md">
          <form onSubmit={submit} className="grid gap-4">
            <DialogHeader>
              <DialogTitle>{title}</DialogTitle>
              <DialogDescription>
                {children ?? 'One short mail per month. No spam.'}
              </DialogDescription>
            </DialogHeader>
            <div className="grid gap-2">
              <Label htmlFor={nameId}>Name</Label>
              <Input
                id={nameId}
                name="name"
                required
                autoComplete="name"
                value={name}
                onChange={event => setName(event.target.value)}
              />
            </div>
            <div className="grid gap-2">
              <Label htmlFor={emailId}>Email</Label>
              <Input id={emailId} name="email" type="email" required autoComplete="email" />
            </div>
            <DialogFooter>
              <DialogClose asChild>
                <Button type="button" variant="outline">
                  Cancel
                </Button>
              </DialogClose>
              <Button type="submit">Subscribe</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
      {thanked !== null && (
        <p role="status" className="text-sm text-muted-foreground">
          Thanks,
          {' '}
          {thanked}
        </p>
      )}
    </div>
  )
}
