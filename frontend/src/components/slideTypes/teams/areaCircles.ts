import type {Xy} from "./labelLayout";

export type Circle = Xy & {radius: number};

/** A circle around all points, hardly larger than the smallest possible one. */
export function circleAround(points: Xy[]): Circle {
    let x = points.reduce((sum, point) => sum + point.x, 0) / points.length;
    let y = points.reduce((sum, point) => sum + point.y, 0) / points.length;
    const distance = (point: Xy) => Math.hypot(point.x - x, point.y - y);
    // Walks towards the farthest point in ever smaller steps.
    for (let step = 1; step <= 200; step++) {
        const farthest = points.reduce((a, b) => distance(b) > distance(a) ? b : a);
        x += (farthest.x - x) / (step + 1);
        y += (farthest.y - y) / (step + 1);
    }
    return {x, y, radius: Math.max(...points.map(distance))};
}
