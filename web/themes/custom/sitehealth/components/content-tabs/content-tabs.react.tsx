import type { ReactNode } from 'react'
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '../../ui/accordion'
import { Card, CardDescription, CardHeader, CardTitle } from '../../ui/card'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../ui/tabs'

interface Props {
  overview?: ReactNode
}

const FAQ = [
  ['What is an island?', 'A component that is rendered on the server and hydrated on its own.'],
  ['When does this one hydrate?', 'With client:visible, once it scrolls into view.'],
  ['Does it work without JavaScript?', 'The content does; switching tabs needs the script.'],
]

const STATS = [
  ['Islands', '6'],
  ['React roots', '1 per island'],
  ['React copies', '1'],
]

// Radix unmounts inactive tab panels. forceMount keeps all of them in the
// server HTML; CSS hides the inactive ones.
const PANEL = 'data-[state=inactive]:hidden'

/**
 * Tabs whose panels are all in the server HTML. A closed accordion item has
 * no content in Radix (not even with forceMount), so the first one is open.
 */
export default function ContentTabs({ overview }: Props) {
  return (
    <Tabs defaultValue="overview" className="w-full max-w-xl">
      <TabsList>
        <TabsTrigger value="overview">Overview</TabsTrigger>
        <TabsTrigger value="faq">FAQ</TabsTrigger>
        <TabsTrigger value="stats">Stats</TabsTrigger>
      </TabsList>
      <TabsContent value="overview" forceMount className={PANEL}>
        <div className="text-sm">{overview ?? 'No overview given.'}</div>
      </TabsContent>
      <TabsContent value="faq" forceMount className={PANEL}>
        <Accordion type="single" collapsible defaultValue="faq-0">
          {FAQ.map(([question, answer], index) => (
            <AccordionItem key={question} value={`faq-${index}`}>
              <AccordionTrigger>{question}</AccordionTrigger>
              <AccordionContent>{answer}</AccordionContent>
            </AccordionItem>
          ))}
        </Accordion>
      </TabsContent>
      <TabsContent value="stats" forceMount className={PANEL}>
        <div className="grid gap-3 sm:grid-cols-3">
          {STATS.map(([label, value]) => (
            <Card key={label} className="gap-2 py-4">
              <CardHeader className="px-4">
                <CardDescription>{label}</CardDescription>
                <CardTitle className="text-2xl">{value}</CardTitle>
              </CardHeader>
            </Card>
          ))}
        </div>
      </TabsContent>
    </Tabs>
  )
}
