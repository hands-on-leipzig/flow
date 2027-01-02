import {distanceKm, type Place} from "./teamPlaces";
import type {Point} from "./teamLanes";
import type {Xy} from "./labelLayout";
import type {MapView} from "./TeamsMap.vue";

export type FarPlace = {place: Place, at: Xy, angle: number, text: string};

/** Towns that were left outside but still lie in the picture, and those that do not. */
export function inPicture(places: Place[], {width, height, project}: MapView, inset: number) {
    const visible = (place: Place) => {
        const {x, y} = project(place.point);
        return x > inset && x < width - inset && y > inset && y < height - inset;
    };
    return {inside: places.filter(visible), outside: places.filter((place) => !visible(place))};
}

/** Where at the edge of the map the arrow to a far town lies. */
export function atEdge(places: Place[], {width, height, project}: MapView, venue: Point | null, inset: number): FarPlace[] {
    const middle = {x: width / 2, y: height / 2};
    return places.map((place) => {
        const target = project(place.point);
        const dx = target.x - middle.x;
        const dy = target.y - middle.y;
        const scale = Math.min(
            (middle.x - inset) / Math.max(Math.abs(dx), 1e-6),
            (middle.y - inset) / Math.max(Math.abs(dy), 1e-6),
            1,
        );
        return {
            place,
            at: {x: middle.x + dx * scale, y: middle.y + dy * scale},
            angle: Math.atan2(dy, dx) * 180 / Math.PI,
            text: venue ? `${place.name}, ${Math.round(distanceKm(place.point, venue))} km` : place.name,
        };
    });
}
