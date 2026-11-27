import type { KeyboardEvent } from 'react'
import type { Resolver } from 'react-hook-form'
import type { Field as FieldProps, Labels } from '../../lib/entity-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { XIcon } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Controller, useForm } from 'react-hook-form'
import { buildSchema, fillLabel, joinTags, parseTags } from '../../lib/entity-form'
import { NavLink } from '../../lib/nav-link'
import { cn } from '../../lib/utils'
import { Badge } from '../../ui/badge'
import { Button } from '../../ui/button'
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '../../ui/field'
import { Input } from '../../ui/input'
import { Popover, PopoverAnchor, PopoverContent } from '../../ui/popover'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../../ui/select'
import { Switch } from '../../ui/switch'
import { Textarea } from '../../ui/textarea'

interface Props {
  action: string
  target?: string
  swap?: string
  hidden?: { name: string, value: string }[]
  submit: { name: string, value: string }
  fields: FieldProps[]
  delete?: { url: string, label: string } | null
  labels: Labels
}

type Values = Record<string, string | boolean>

interface Htmx {
  ajax: (verb: string, path: string, context: Record<string, unknown>) => Promise<unknown>
}

const DEBOUNCE_MS = 250

/**
 * A Form API form rendered with shadcn fields. Drupal builds the form and
 * handles the POST; this island checks the input with Zod and then sends the
 * same request through htmx, so redirects, messages and server errors work as
 * for the plain form. The form carries no hx-* attributes: htmx would send the
 * request before Zod has run.
 */
export default function EntityForm({ action, target, swap, hidden = [], submit, fields, delete: deleteLink, labels }: Props) {
  const formRef = useRef<HTMLFormElement>(null)
  const [hydrated, setHydrated] = useState(false)
  const [pending, setPending] = useState(false)
  useEffect(() => setHydrated(true), [])

  const schema = useMemo(() => buildSchema(fields, labels), [fields, labels])
  const { control, handleSubmit } = useForm<Values>({
    defaultValues: Object.fromEntries(fields.map(field => [field.id, field.value])),
    resolver: zodResolver(schema) as unknown as Resolver<Values>,
  })

  function send() {
    const htmx = (window as unknown as { htmx?: Htmx }).htmx
    if (!formRef.current || !htmx) {
      return
    }
    setPending(true)
    // The source form supplies its fields; the button is not part of a
    // programmatic request.
    htmx
      .ajax('POST', action, { source: formRef.current, target, swap, values: { [submit.name]: submit.value } })
      .catch(() => {})
      .finally(() => setPending(false))
  }

  return (
    <form ref={formRef} method="post" action={action} noValidate onSubmit={handleSubmit(send)} className="max-w-2xl">
      {hidden.map(input => (
        <input key={input.name} type="hidden" name={input.name} value={input.value} />
      ))}
      <FieldGroup>
        {fields.map(field => (
          <Controller
            key={field.id}
            control={control}
            name={field.id}
            render={({ field: state, fieldState }) => {
              const error = fieldState.error?.message ?? (fieldState.isDirty ? null : field.errors)
              const describedBy = [field.description && `${field.id}-description`, error && `${field.id}-error`]
                .filter(Boolean)
                .join(' ') || undefined
              const common = {
                'id': field.id,
                'aria-invalid': error ? true : undefined,
                'aria-required': field.required ? true : undefined,
                'aria-describedby': describedBy,
              } as const
              const value = state.value as string
              const label = (
                <FieldLabel htmlFor={field.id}>
                  {field.label}
                  {field.required && <span aria-hidden="true" className="-ml-1 text-destructive">*</span>}
                </FieldLabel>
              )
              const help = (
                <>
                  {field.description && (
                    <FieldDescription id={`${field.id}-description`}>{field.description}</FieldDescription>
                  )}
                  {error && <FieldError id={`${field.id}-error`}>{error}</FieldError>}
                </>
              )

              switch (field.kind) {
                case 'checkbox':
                  return (
                    <Field orientation="horizontal" data-invalid={error ? true : undefined}>
                      <Switch
                        {...common}
                        checked={state.value === true}
                        onCheckedChange={state.onChange}
                        onBlur={state.onBlur}
                      />
                      {/* Radix' own hidden input has no name here: this one is deterministic, also in the server markup. */}
                      {state.value === true && <input type="hidden" name={field.name} value={field.returnValue} />}
                      <div className="flex flex-col gap-1.5">
                        {label}
                        {help}
                      </div>
                    </Field>
                  )
                case 'select':
                  return (
                    <Field data-invalid={error ? true : undefined}>
                      {label}
                      <Select value={value} onValueChange={state.onChange}>
                        <SelectTrigger {...common} className="w-full" onBlur={state.onBlur}>
                          {/* Explicit text: Radix fills an empty SelectValue only in the browser. */}
                          <SelectValue>{field.options.find(option => option.value === value)?.label}</SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                          {field.options.map(option => (
                            <SelectItem key={option.value} value={option.value}>
                              {option.label}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                      <input type="hidden" name={field.name} value={value} />
                      {help}
                    </Field>
                  )
                case 'textarea':
                  return (
                    <Field data-invalid={error ? true : undefined}>
                      {label}
                      <Textarea {...common} {...state} name={field.name} rows={field.rows} value={value} />
                      {help}
                    </Field>
                  )
                case 'tags':
                  return (
                    <Field data-invalid={error ? true : undefined}>
                      {label}
                      <TagsInput
                        {...common}
                        value={value}
                        onChange={state.onChange}
                        onBlur={state.onBlur}
                        url={field.autocompleteUrl}
                        labels={labels}
                      />
                      <input type="hidden" name={field.name} value={value} />
                      {help}
                    </Field>
                  )
                default:
                  return (
                    <Field data-invalid={error ? true : undefined}>
                      {label}
                      <Input
                        {...common}
                        {...state}
                        name={field.name}
                        value={value}
                        type={field.kind === 'text' ? 'text' : field.kind}
                        maxLength={field.kind === 'number' ? undefined : (field.maxLength ?? undefined)}
                        min={field.kind === 'number' ? (field.min ?? undefined) : undefined}
                        max={field.kind === 'number' ? (field.max ?? undefined) : undefined}
                        step={field.kind === 'number' ? (field.step ?? undefined) : undefined}
                      />
                      {help}
                    </Field>
                  )
              }
            }}
          />
        ))}
        <div className="flex gap-2">
          <Button type="submit" name={submit.name} value={submit.value} disabled={!hydrated || pending}>
            {pending ? labels.saving : submit.value}
          </Button>
          {deleteLink && (
            <Button variant="destructive" asChild>
              <NavLink href={deleteLink.url}>{deleteLink.label}</NavLink>
            </Button>
          )}
        </div>
      </FieldGroup>
    </form>
  )
}

interface TagsInputProps {
  'id': string
  'value': string
  'onChange': (value: string) => void
  'onBlur': () => void
  'url': string
  'labels': Labels
  'aria-invalid'?: boolean
  'aria-required'?: boolean
  'aria-describedby'?: string
}

/** Chips plus a combobox that suggests from Drupal's entity autocomplete. */
function TagsInput({ id, value, onChange, onBlur, url, labels, ...aria }: TagsInputProps) {
  const items = useMemo(() => parseTags(value), [value])
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<string[]>([])
  const [searched, setSearched] = useState(false)
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(0)
  const inputRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    const q = query.trim()
    if (!q) {
      return
    }
    const controller = new AbortController()
    const timer = setTimeout(async () => {
      try {
        const response = await fetch(`${url}${url.includes('?') ? '&' : '?'}q=${encodeURIComponent(q)}`, {
          signal: controller.signal,
          headers: { Accept: 'application/json' },
        })
        const data = (await response.json()) as { value: string, label: string }[]
        // The value is the tags string of one match, already quoted by Drupal.
        setResults(data.flatMap(match => parseTags(match.value).slice(0, 1)))
      }
      catch {
        if (controller.signal.aborted) {
          return
        }
        setResults([])
      }
      setActive(0)
      setSearched(true)
    }, DEBOUNCE_MS)
    return () => {
      clearTimeout(timer)
      controller.abort()
    }
  }, [query, url])

  const options = results.filter(result => !items.includes(result))
  const expanded = open && query.trim() !== '' && (options.length > 0 || searched)

  function add(item: string) {
    onChange(joinTags([...items, item]))
    setQuery('')
    setActive(0)
    inputRef.current?.focus()
  }

  function remove(item: string) {
    onChange(joinTags(items.filter(other => other !== item)))
    inputRef.current?.focus()
  }

  function onKeyDown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      setOpen(true)
      if (options.length) {
        const step = event.key === 'ArrowDown' ? 1 : -1
        setActive((active + step + options.length) % options.length)
      }
    }
    else if (event.key === 'Enter') {
      // Enter picks a suggestion; it must never submit the form.
      event.preventDefault()
      if (expanded && options[active]) {
        add(options[active])
      }
    }
    else if (event.key === 'Escape' && expanded) {
      event.preventDefault()
      setOpen(false)
    }
    else if (event.key === 'Backspace' && query === '' && items.length) {
      remove(items[items.length - 1])
    }
  }

  return (
    <Popover open={expanded}>
      <PopoverAnchor asChild>
        <div
          aria-invalid={aria['aria-invalid']}
          className={cn(
            'flex min-h-9 w-full flex-wrap items-center gap-1.5 rounded-md border border-input bg-transparent px-2 py-1 shadow-xs transition-[color,box-shadow] dark:bg-input/30',
            'focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50',
            'aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40',
          )}
        >
          {items.map(item => (
            <Badge key={item} variant="secondary" className="gap-1 pr-1">
              {item}
              <button
                type="button"
                aria-label={fillLabel(labels.remove, { '@label': item })}
                onClick={() => remove(item)}
                className="rounded-full outline-none hover:bg-foreground/10 focus-visible:ring-[3px] focus-visible:ring-ring/50"
              >
                <XIcon />
              </button>
            </Badge>
          ))}
          <input
            {...aria}
            ref={inputRef}
            id={id}
            type="text"
            role="combobox"
            autoComplete="off"
            aria-autocomplete="list"
            aria-expanded={expanded}
            aria-controls={`${id}-listbox`}
            aria-activedescendant={expanded && options[active] ? `${id}-option-${active}` : undefined}
            value={query}
            onChange={(event) => {
              setQuery(event.target.value)
              setSearched(false)
              setOpen(true)
            }}
            onKeyDown={onKeyDown}
            onFocus={() => setOpen(true)}
            onBlur={() => {
              setOpen(false)
              onBlur()
            }}
            className="min-w-24 flex-1 bg-transparent px-1 py-0.5 text-base outline-none placeholder:text-muted-foreground md:text-sm"
          />
        </div>
      </PopoverAnchor>
      <PopoverContent
        align="start"
        className="w-(--radix-popover-trigger-width) p-1"
        onOpenAutoFocus={event => event.preventDefault()}
        onInteractOutside={event => event.preventDefault()}
      >
        <ul id={`${id}-listbox`} role="listbox" className="flex flex-col">
          {options.length === 0 && (
            <li role="presentation" className="px-2 py-1.5 text-sm text-muted-foreground">{labels.noResults}</li>
          )}
          {options.map((option, index) => (
            // Keyboard users pick through the combobox input (arrows and Enter).
            // eslint-disable-next-line jsx-a11y/click-events-have-key-events
            <li
              key={option}
              id={`${id}-option-${index}`}
              role="option"
              aria-selected={index === active}
              // Keep the focus in the input, or its blur would close the list first.
              onMouseDown={event => event.preventDefault()}
              // Keyboard users pick through the combobox input (arrows and Enter).

              onClick={() => add(option)}
              onMouseEnter={() => setActive(index)}
              className={cn(
                'cursor-default rounded-sm px-2 py-1.5 text-sm',
                index === active && 'bg-accent text-accent-foreground',
              )}
            >
              {option}
            </li>
          ))}
        </ul>
      </PopoverContent>
    </Popover>
  )
}
