import { ConstructionIcon } from 'lucide-react'
import { Card, CardDescription, CardHeader, CardTitle } from '../../ui/card'

interface Props {
  title?: string
  description?: string
}

/**
 * Rendered on the server only (no client directive): no hooks, no handlers.
 * The texts arrive translated from PHP.
 */
export default function EmptyState({ title = '', description = '' }: Props) {
  return (
    <Card className="mx-auto max-w-xl border-dashed shadow-none">
      <CardHeader className="items-center text-center">
        <div className="mb-2 flex size-12 items-center justify-center rounded-full bg-muted text-muted-foreground">
          <ConstructionIcon className="size-6" aria-hidden="true" />
        </div>
        <CardTitle className="text-lg">{title}</CardTitle>
        <CardDescription>{description}</CardDescription>
      </CardHeader>
    </Card>
  )
}
