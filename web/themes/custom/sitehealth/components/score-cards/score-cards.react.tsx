import { cn } from '../../lib/utils'
import { Card, CardContent, CardHeader, CardTitle } from '../../ui/card'

type Metric = 'performance' | 'accessibility' | 'best_practices' | 'seo'

interface ScoreCard {
  key: Metric
  label: string
  score: string
  delta: string | null
}

interface Props {
  title?: string
  cards?: ScoreCard[]
}

/**
 * A decorative ring: the arc reflects the score (0–100). The number and the
 * delta next to it carry the meaning, so the SVG is hidden from a11y.
 */
function ScoreRing({ score }: { score: string }) {
  const parsed = Number.parseFloat(score)
  const value = Number.isFinite(parsed) ? Math.min(Math.max(parsed, 0), 100) : 0

  return (
    <svg viewBox="0 0 36 36" className="size-14 shrink-0 -rotate-90" aria-hidden="true">
      <circle cx="18" cy="18" r="16" fill="none" strokeWidth="3" className="stroke-muted" />
      {value > 0 && (
        <circle
          cx="18"
          cy="18"
          r="16"
          fill="none"
          strokeWidth="3"
          strokeLinecap="round"
          pathLength="100"
          strokeDasharray={`${value} 100`}
          className="stroke-primary"
        />
      )}
    </svg>
  )
}

/**
 * Rendered on the server only (no client directive): no hooks, no handlers.
 * The texts arrive translated from PHP.
 */
export default function ScoreCards({ title = '', cards = [] }: Props) {
  return (
    <section className="flex flex-col gap-4">
      <h2 className="text-lg font-semibold tracking-tight">{title}</h2>
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {cards.map(card => (
          <Card key={card.key} className="gap-3 py-4">
            <CardHeader>
              <CardTitle className="text-sm font-medium text-muted-foreground">{card.label}</CardTitle>
            </CardHeader>
            <CardContent className="flex items-center gap-3">
              <ScoreRing score={card.score} />
              <div className="flex flex-col gap-1">
                <span className="text-2xl font-semibold tabular-nums">{card.score}</span>
                {card.delta && (
                  <span
                    className={cn(
                      'text-sm tabular-nums text-muted-foreground',
                      (card.delta.startsWith('-') || card.delta.startsWith('−')) && 'text-destructive',
                    )}
                  >
                    {card.delta}
                  </span>
                )}
              </div>
            </CardContent>
          </Card>
        ))}
      </div>
    </section>
  )
}
