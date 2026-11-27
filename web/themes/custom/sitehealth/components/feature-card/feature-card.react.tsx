import type { ReactNode } from 'react'
import { Badge } from '../../ui/badge'
import { Button } from '../../ui/button'
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
} from '../../ui/card'

interface Props {
  title?: string
  badge?: string
  href?: string
  cta?: string
  children?: ReactNode
}

/**
 * A card rendered on the server only (no client directive): it uses no hooks
 * and no event handlers, so the HTML is complete without JavaScript.
 */
export default function FeatureCard({
  title = 'Server-rendered card',
  badge = 'Zero JS',
  href = '#',
  cta = 'Learn more',
  children,
}: Props) {
  return (
    <Card className="max-w-sm">
      <CardHeader>
        <CardTitle>{title}</CardTitle>
        <CardDescription>shadcn/ui, rendered by React on the server.</CardDescription>
        {badge && (
          <CardAction>
            <Badge variant="secondary">{badge}</Badge>
          </CardAction>
        )}
      </CardHeader>
      <CardContent className="text-sm">
        {children ?? 'This island ships as HTML only: no hydration, no script.'}
      </CardContent>
      <CardFooter>
        <Button asChild variant="outline">
          <a href={href}>{cta}</a>
        </Button>
      </CardFooter>
    </Card>
  )
}
