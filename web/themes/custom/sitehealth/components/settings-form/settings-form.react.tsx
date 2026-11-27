import type { FormEvent } from 'react'
import { useId, useState } from 'react'
import { toast } from 'sonner'
import { Button } from '../../ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../ui/card'
import { Checkbox } from '../../ui/checkbox'
import { Input } from '../../ui/input'
import { Label } from '../../ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../ui/select'
import { Toaster } from '../../ui/sonner'
import { Switch } from '../../ui/switch'

interface Props {
  heading?: string
}

const PLANS: Record<string, string> = { free: 'Free', pro: 'Pro', team: 'Team' }

/**
 * A settings form that confirms with a toast. The Toaster is rendered in
 * this island: providers and toasters don't reach across islands.
 */
export default function SettingsForm({ heading = 'Account settings' }: Props) {
  const [notifications, setNotifications] = useState(true)
  const [terms, setTerms] = useState(false)
  const [plan, setPlan] = useState('free')
  const id = useId()

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    toast.success('Settings saved', {
      description: `Plan: ${plan}, notifications ${notifications ? 'on' : 'off'}.`,
    })
  }

  return (
    <Card className="max-w-md">
      <CardHeader>
        <CardTitle>{heading}</CardTitle>
        <CardDescription>Nothing is stored: this form only shows a toast.</CardDescription>
      </CardHeader>
      <CardContent>
        <form onSubmit={submit} className="grid gap-5">
          <div className="flex items-center justify-between gap-4">
            <Label htmlFor={`${id}-notifications`}>Email notifications</Label>
            <Switch
              id={`${id}-notifications`}
              checked={notifications}
              onCheckedChange={setNotifications}
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor={`${id}-plan`}>Plan</Label>
            <Select value={plan} onValueChange={setPlan}>
              <SelectTrigger id={`${id}-plan`} className="w-full">
                {/* Explicit text: Radix fills an empty SelectValue only in the browser. */}
                <SelectValue>{PLANS[plan]}</SelectValue>
              </SelectTrigger>
              <SelectContent>
                {Object.entries(PLANS).map(([value, label]) => (
                  <SelectItem key={value} value={value}>
                    {label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="grid gap-2">
            <Label htmlFor={`${id}-name`}>Display name</Label>
            <Input id={`${id}-name`} name="display_name" placeholder="Ada" />
          </div>
          <div className="flex items-center gap-2">
            <Checkbox
              id={`${id}-terms`}
              checked={terms}
              onCheckedChange={checked => setTerms(checked === true)}
            />
            <Label htmlFor={`${id}-terms`}>I accept the terms</Label>
          </div>
          <Button type="submit" disabled={!terms}>
            Save
          </Button>
        </form>
      </CardContent>
      <Toaster position="bottom-right" />
    </Card>
  )
}
