/** Colours of the result tables. The former defaults, stored in older slides, count as not chosen. */
const DEFAULTS = {
    textColor: ['#0f172a', '#222222'],
    tableBackgroundColor: ['rgba(255, 255, 255, 0.92)', 'rgba(255, 255, 255, 0.4)'],
    tableBorderColor: ['#e2e8f0', '#000000'],
};

export type ResultTableColors = Record<keyof typeof DEFAULTS, string>;

export function readResultTableColors(data: any): ResultTableColors {
    return Object.fromEntries(Object.entries(DEFAULTS).map(([name, [current, former]]) =>
        [name, !data[name] || data[name] === former ? current : data[name]])) as ResultTableColors;
}
