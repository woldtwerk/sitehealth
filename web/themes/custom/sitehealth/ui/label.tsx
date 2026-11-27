// Copied from shadcn/ui (new-york-v4, https://github.com/shadcn-ui/ui).
// MIT License, Copyright (c) 2023 shadcn: see ./LICENSE-shadcn.txt.

import { Label as LabelPrimitive } from 'radix-ui'
import * as React from 'react'
import { cn } from '../lib/utils'

function Label({ className, ...props }: React.ComponentProps<typeof LabelPrimitive.Root>) {
  return (
    <LabelPrimitive.Root
      data-slot="label"
      className={cn(
        'flex items-center gap-2 text-sm leading-none font-medium select-none group-data-[disabled=true]:pointer-events-none group-data-[disabled=true]:opacity-50 peer-disabled:cursor-not-allowed peer-disabled:opacity-50',
        className,
      )}
      {...props}
    />
  )
}

export { Label }
