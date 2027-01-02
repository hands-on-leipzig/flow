/** Finds a place for every label next to its town so that labels cover neither each other nor a town. */

export type Xy = {x: number, y: number};
export type Box = Xy & {w: number, h: number};

export type LabelItem = {
    key: string,
    anchor: Xy,
    /** Width of each name, in letter heights. */
    widths: number[],
    /** Width of the line above the names, 0 without one. */
    header: number,
    /** Gets its place before all others. */
    first?: boolean,
};

export type PlacedLabel = {
    key: string,
    box: Box,
    /** Number of names that are shown; the others are only counted. */
    shown: number,
    rows: number,
    /** Where the line to the town ends. */
    tip: Xy,
};

// All in letter heights; the styles of TeamsMapLabels use the same.
export const ROW = 1.35;
export const PADDING = {x: 0.5, y: 0.3};
export const LOGO = 1.6;
export const COLUMN_GAP = 0.8;
const MORE_WIDTH = 6;
const ROWS_PER_COLUMN = 6;
const MARGIN = 0.25;

function size(item: LabelItem, shown: number) {
    const rest = item.widths.length - shown;
    const lines = shown + (rest ? 1 : 0);
    const columns = Math.max(1, Math.ceil(lines / ROWS_PER_COLUMN));
    const rows = Math.ceil(lines / columns);
    const column = Math.max(...item.widths.slice(0, shown).map((width) => width + LOGO), rest ? MORE_WIDTH : 0);
    return {
        rows,
        w: Math.max(columns * column + (columns - 1) * COLUMN_GAP, item.header) + 2 * PADDING.x,
        h: (rows + (item.header ? 1 : 0)) * ROW + 2 * PADDING.y,
    };
}

const overlap = (a: Box, b: Box, margin: number) =>
    a.x < b.x + b.w + margin && b.x < a.x + a.w + margin && a.y < b.y + b.h + margin && b.y < a.y + a.h + margin;

const nearest = (box: Box, point: Xy): Xy => ({
    x: Math.min(Math.max(point.x, box.x), box.x + box.w),
    y: Math.min(Math.max(point.y, box.y), box.y + box.h),
});

const side = (a: Xy, b: Xy, c: Xy) => Math.sign((b.x - a.x) * (c.y - a.y) - (b.y - a.y) * (c.x - a.x));
const crosses = (a: [Xy, Xy], b: [Xy, Xy]) =>
    side(...a, b[0]) !== side(...a, b[1]) && side(...b, a[0]) !== side(...b, a[1]);

/** Whether the line runs below the box. */
function runsBelow([from, to]: [Xy, Xy], box: Box): boolean {
    const corner = (x: number, y: number) => ({x: box.x + x * box.w, y: box.y + y * box.h});
    const inside = ({x, y}: Xy) => x > box.x && x < box.x + box.w && y > box.y && y < box.y + box.h;
    return inside(from) || inside(to)
        || crosses([from, to], [corner(0, 0), corner(1, 1)]) || crosses([from, to], [corner(0, 1), corner(1, 0)]);
}

// Above the town first, then around it.
const ANGLES = Array.from({length: 24}, (_, index) => (index % 2 ? 1 : -1) * Math.ceil(index / 2) * Math.PI / 12);
const GAPS = [0.6, 1.4, 2.4, 3.6, 5, 7, 9, 12, 15, 19, 24];

type Options = {width: number, height: number, obstacles: Box[], letter: number, cut: boolean};

/** With `cut`, a label without a place is shortened until it finds one. Null for those that find none. */
function arrange(items: LabelItem[], {width, height, obstacles, letter, cut}: Options): (PlacedLabel | null)[] {
    const taken = [...obstacles];
    const boxes: Box[] = [];
    const lines: [Xy, Xy][] = [];
    const edge = MARGIN * letter;

    function findPlace({anchor}: LabelItem, w: number, h: number) {
        let best: {cost: number, box: Box, tip: Xy} | null = null;
        for (const gap of GAPS) {
            if (best && best.cost <= gap) break;
            for (const [index, angle] of ANGLES.entries()) {
                const cost = gap + index * 0.04;
                if (best && best.cost <= cost) break;
                const direction = {x: Math.sin(angle), y: -Math.cos(angle)};
                const reach = Math.min(
                    w / 2 / Math.max(Math.abs(direction.x), 1e-6),
                    h / 2 / Math.max(Math.abs(direction.y), 1e-6),
                ) + gap * letter;
                const box = {x: anchor.x + direction.x * reach - w / 2, y: anchor.y + direction.y * reach - h / 2, w, h};
                if (box.x < edge || box.y < edge || box.x + w > width - edge || box.y + h > height - edge) continue;
                if (taken.some((other) => overlap(box, other, edge))) continue;
                const tip = nearest(box, anchor);
                const line: [Xy, Xy] = [anchor, tip];
                if (boxes.some((other) => runsBelow(line, other)) || lines.some((other) => runsBelow(other, box))) continue;
                const total = cost + 4 * lines.filter((other) => crosses(line, other)).length;
                if (!best || total < best.cost) best = {cost: total, box, tip};
            }
        }
        return best;
    }

    const result = new Map<string, PlacedLabel>();
    const area = (item: LabelItem) => {
        const {w, h} = size(item, item.widths.length);
        return w * h;
    };
    const order = [...items].sort((a, b) => Number(b.first ?? false) - Number(a.first ?? false) || area(b) - area(a));
    for (const item of order) {
        const all = item.widths.length;
        for (const shown of [all, ...cut ? [8, 6, 5, 4, 3, 2, 1, 0].filter((count) => count < all - 1) : []]) {
            const {rows, w, h} = size(item, shown);
            const best = findPlace(item, w * letter, h * letter);
            if (!best) continue;
            taken.push(best.box);
            boxes.push(best.box);
            lines.push([item.anchor, best.tip]);
            result.set(item.key, {key: item.key, box: best.box, tip: best.tip, shown, rows});
            break;
        }
        if (!cut && !result.has(item.key)) break;
    }
    return items.map((item) => result.get(item.key) ?? null);
}

/**
 * The largest letters with which everything fits. If even the smallest are too large,
 * long labels are cut, and what still finds no place stays a mere dot.
 */
export function layoutLabels(items: LabelItem[], options: {
    width: number, height: number, obstacles: Box[], largest: number, smallest: number,
}) {
    const {largest, smallest, ...area} = options;
    for (let step = 0; step <= 8; step++) {
        const letter = largest - (largest - smallest) * step / 8;
        const labels = arrange(items, {...area, letter, cut: false});
        if (labels.every(Boolean)) return {letter, labels, complete: true};
    }
    return {letter: smallest, labels: arrange(items, {...area, letter: smallest, cut: true}), complete: false};
}
