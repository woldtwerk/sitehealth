import { Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'

type MetricKey = 'performance' | 'accessibility' | 'best_practices' | 'seo'

interface Metric {
  key: MetricKey
  label: string
}

interface Measurement {
  label: string
  performance: number | null
  accessibility: number | null
  best_practices: number | null
  seo: number | null
}

interface Props {
  title?: string
  summary?: string
  metrics?: Metric[]
  series?: Measurement[]
}

// A fixed height (also in the wrapper's h-[280px] class below):
// ResponsiveContainer measures the DOM, which the server sidecar does not
// have, so the server markup is empty and the chart appears once the island
// hydrates in the browser. The fluid width fits narrow screens, so no
// horizontal scrolling is needed.
const CHART_HEIGHT = 280

// The chart tokens of the theme, so the lines follow dark mode and the
// monochrome palette. recharts' default colour is the same for every line.
// The tokens are a greyscale ramp, so lightness alone does not separate four
// lines: each metric also gets its own dash pattern.
const STYLES: Record<MetricKey, { stroke: string, strokeDasharray?: string }> = {
  performance: { stroke: 'var(--chart-1)' },
  accessibility: { stroke: 'var(--chart-2)', strokeDasharray: '8 3' },
  best_practices: { stroke: 'var(--chart-3)', strokeDasharray: '2 3' },
  seo: { stroke: 'var(--chart-4)', strokeDasharray: '10 3 2 3' },
}

/**
 * Client-rendered with client:visible (the chart sits below the fold): the
 * SVG is complete only once JavaScript has run. The texts arrive translated
 * from PHP.
 */
export default function TrendChart({
  title = '',
  summary = '',
  metrics = [],
  series = [],
}: Props) {
  if (series.length === 0) {
    return null
  }
  return (
    <section className="flex flex-col gap-4">
      <h2 className="text-lg font-semibold tracking-tight">{title}</h2>
      <div className="h-[280px] w-full min-w-0" role="img" aria-label={summary}>
        <ResponsiveContainer width="100%" height={CHART_HEIGHT}>
          <LineChart
            data={series}
            margin={{ top: 8, right: 16, bottom: 8, left: 0 }}
          >
            <XAxis dataKey="label" tickLine={false} axisLine={false} />
            <YAxis domain={[0, 100]} tickLine={false} axisLine={false} width={36} />
            <Tooltip />
            <Legend />
            {metrics.map(metric => (
              <Line
                key={metric.key}
                type="monotone"
                dataKey={metric.key}
                name={metric.label}
                stroke={STYLES[metric.key].stroke}
                strokeDasharray={STYLES[metric.key].strokeDasharray}
                strokeWidth={2}
                dot={false}
                connectNulls
                isAnimationActive={false}
              />
            ))}
          </LineChart>
        </ResponsiveContainer>
      </div>
    </section>
  )
}
