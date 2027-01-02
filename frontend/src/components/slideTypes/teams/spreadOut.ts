import type {Xy} from "./labelLayout";

/** Pushes points apart until they keep the distance from each other and from the fixed ones, within the area. */
export function spreadOut(points: Xy[], fixed: Xy[], distance: number, area: {width: number, height: number}): Xy[] {
    const spots = points.map((point) => ({...point}));
    const clamp = (value: number, most: number) => Math.min(Math.max(value, distance / 2), most - distance / 2);
    for (let round = 0; round < 200; round++) {
        let moved = false;
        spots.forEach((spot, index) => {
            [...spots.slice(index + 1).map((other) => ({other, loose: true})), ...fixed.map((other) => ({other, loose: false}))]
                .forEach(({other, loose}, position) => {
                    let dx = spot.x - other.x;
                    let dy = spot.y - other.y;
                    let apart = Math.hypot(dx, dy);
                    if (apart >= distance - 0.5) return;
                    // The same spot: every point leaves in another direction.
                    if (apart < 0.01) [dx, dy, apart] = [Math.cos(index + position), Math.sin(index + position), 1];
                    const push = (distance - Math.hypot(spot.x - other.x, spot.y - other.y)) * (loose ? 0.5 : 1);
                    spot.x += dx / apart * push;
                    spot.y += dy / apart * push;
                    if (loose) {
                        other.x -= dx / apart * push;
                        other.y -= dy / apart * push;
                    }
                    moved = true;
                });
        });
        spots.forEach((spot) => {
            spot.x = clamp(spot.x, area.width);
            spot.y = clamp(spot.y, area.height);
        });
        if (!moved) break;
    }
    return spots;
}
