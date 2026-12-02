import * as React from "react"

import { cn } from "@/lib/utils"

// Indikator tepi kanan (W4-03): strip gradient non-scrolling di tepi viewport
// muncul hanya saat masih ada konten di luar viewport kanan. Sel terakhir diberi
// ruang (W5-02) agar fade tidak menutupi angka/header.
const TABLE_EDGE_RIGHT = [
  "after:pointer-events-none after:absolute after:inset-y-0 after:right-0",
  "after:z-10 after:w-12 after:bg-linear-to-r",
  "after:from-transparent after:via-background/80 after:to-background",
  "after:shadow-[inset_-1px_0_0_var(--border),",
  "inset_-10px_0_8px_-8px_color-mix(in_oklab,var(--foreground)_18%,transparent)]",
].join(" ")

// Butir 1 (#777): petunjuk geser yang lebih tegas di ponsel — bayangan tepi
// lebih pekat dan scrollbar horizontal yang tetap tampak saat disentuh.
// Hanya berlaku di layar sempit; tampilan desktop tidak berubah.
const MOBILE_EDGE_SHADOW =
  "max-sm:after:shadow-[inset_-12px_0_12px_-10px_color-mix(in_oklab,var(--foreground)_40%,transparent)]"

const MOBILE_SCROLL_CUE = [
  "max-sm:[scrollbar-width:thin]",
  "max-sm:[scrollbar-color:var(--scrollbar-thumb)_transparent]",
  "max-sm:[&::-webkit-scrollbar]:h-2",
  "max-sm:[&::-webkit-scrollbar-thumb]:rounded-full",
  "max-sm:[&::-webkit-scrollbar-thumb]:bg-[var(--scrollbar-thumb)]",
].join(" ")

const ACTIONS_SHADOW =
  "[&_[data-sticky-column=actions]]:before:content-[''] [&_[data-sticky-column=actions]]:before:pointer-events-none [&_[data-sticky-column=actions]]:before:absolute [&_[data-sticky-column=actions]]:before:inset-y-0 [&_[data-sticky-column=actions]]:before:-left-3 [&_[data-sticky-column=actions]]:before:w-3 [&_[data-sticky-column=actions]]:before:bg-linear-to-l [&_[data-sticky-column=actions]]:before:from-foreground/15 [&_[data-sticky-column=actions]]:before:to-transparent"

// Butir 1 (#713): bayangan kanan kolom identitas sticky hanya muncul saat
// tabel tergeser ke kiri (scrollLeft > 0), dan hanya di ponsel. Bayangan
// blur (box-shadow, token foreground) menggantikan strip gradient yang
// terbaca sebagai pita abu tebal.
const IDENTITY_EDGE_SHADOW = [
  "max-md:[&_[data-sticky-column=identity]]:after:content-['']",
  "max-md:[&_[data-sticky-column=identity]]:after:pointer-events-none",
  "max-md:[&_[data-sticky-column=identity]]:after:absolute",
  "max-md:[&_[data-sticky-column=identity]]:after:inset-y-0",
  "max-md:[&_[data-sticky-column=identity]]:after:right-0",
  "max-md:[&_[data-sticky-column=identity]]:after:w-px",
  "max-md:[&_[data-sticky-column=identity]]:after:shadow-[4px_0_10px_0_color-mix(in_oklab,var(--foreground)_16%,transparent)]",
].join(" ")

type TableProps = React.ComponentProps<"table"> & {
  edgeFade?: boolean
  /** Kelas tambahan untuk kontainer scroll horizontal (mis. max-height ponsel). */
  scrollClassName?: string
}

function Table({
  className,
  edgeFade = true,
  scrollClassName,
  ...props
}: Readonly<TableProps>) {
  const scrollRef = React.useRef<HTMLDivElement>(null)
  const [canScrollRight, setCanScrollRight] = React.useState(false)
  const [scrolledLeft, setScrolledLeft] = React.useState(false)
  const showEdgeFade = edgeFade && canScrollRight

  React.useEffect(() => {
    const el = scrollRef.current
    if (!el) return

    const update = () => {
      const next = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
      setCanScrollRight((prev) => (prev === next ? prev : next))
      const nextScrolledLeft = el.scrollLeft > 0
      setScrolledLeft((prev) => (prev === nextScrolledLeft ? prev : nextScrolledLeft))
    }

    update()
    el.addEventListener("scroll", update, { passive: true })
    window.addEventListener("resize", update)

    // Lebar tabel bertambah setelah data async masuk; observer menjaga
    // indikator tetap akurat tanpa menunggu scroll (W6-01).
    const observer =
      typeof ResizeObserver === "undefined"
        ? null
        : new ResizeObserver(update)
    observer?.observe(el)
    const table = el.querySelector("table")
    if (table) observer?.observe(table)

    return () => {
      el.removeEventListener("scroll", update)
      window.removeEventListener("resize", update)
      observer?.disconnect()
    }
  }, [])

  return (
    <div
      data-slot="table-container"
      data-overflow-right={canScrollRight || undefined}
      data-scrolled-left={scrolledLeft || undefined}
      className={cn(
        "relative @container w-full min-w-0",
        showEdgeFade && TABLE_EDGE_RIGHT,
        showEdgeFade && MOBILE_EDGE_SHADOW,
        showEdgeFade &&
          "[&_td:last-child]:pr-5 [&_th:last-child]:pr-5",
        showEdgeFade && ACTIONS_SHADOW,
        scrolledLeft && IDENTITY_EDGE_SHADOW
      )}
    >
      <div
        ref={scrollRef}
        className={cn(
          "w-full min-w-0 overflow-x-auto",
          MOBILE_SCROLL_CUE,
          scrollClassName
        )}
      >
        <table
          data-slot="table"
          className={cn("w-full caption-bottom text-sm", className)}
          {...props}
        />
      </div>
    </div>
  )
}

function TableHeader({
  className,
  ...props
}: Readonly<React.ComponentProps<"thead">>) {
  return (
    <thead
      data-slot="table-header"
      className={cn("[&_tr]:border-b", className)}
      {...props}
    />
  )
}

function TableBody({
  className,
  ...props
}: Readonly<React.ComponentProps<"tbody">>) {
  return (
    <tbody
      data-slot="table-body"
      className={cn("[&_tr:last-child]:border-0", className)}
      {...props}
    />
  )
}

function TableFooter({
  className,
  ...props
}: Readonly<React.ComponentProps<"tfoot">>) {
  return (
    <tfoot
      data-slot="table-footer"
      className={cn(
        "relative z-10 bg-muted/50 border-t font-medium [&>tr]:last:border-b-0",
        className
      )}
      {...props}
    />
  )
}

function TableRow({
  className,
  ...props
}: Readonly<React.ComponentProps<"tr">>) {
  return (
    <tr
      data-slot="table-row"
      className={cn(
        "hover:bg-muted/50 data-[state=selected]:bg-muted border-b transition-colors",
        className
      )}
      {...props}
    />
  )
}

function TableHead({
  className,
  ...props
}: Readonly<React.ComponentProps<"th">>) {
  return (
    <th
      data-slot="table-head"
      className={cn(
        "text-foreground h-10 px-2 text-left align-middle font-medium whitespace-nowrap [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]",
        className
      )}
      {...props}
    />
  )
}

function TableCell({
  className,
  ...props
}: Readonly<React.ComponentProps<"td">>) {
  return (
    <td
      data-slot="table-cell"
      className={cn(
        "p-2 align-middle whitespace-nowrap [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]",
        className
      )}
      {...props}
    />
  )
}

function TableCaption({
  className,
  ...props
}: Readonly<React.ComponentProps<"caption">>) {
  return (
    <caption
      data-slot="table-caption"
      className={cn("text-muted-foreground mt-4 text-sm", className)}
      {...props}
    />
  )
}

export {
  Table,
  TableHeader,
  TableBody,
  TableFooter,
  TableHead,
  TableRow,
  TableCell,
  TableCaption,
}
