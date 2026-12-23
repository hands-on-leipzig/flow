/**
 * Local design stand-in for the public results page.
 * Open /score/ergebnisse/entwurf while the FLOW frontend is running.
 */
export function scorPublishedPreview() {
  const team = (number: number, name: string) => ({number, name})

  return {
    event: {name: 'Entwurf Ergebnisse'},
    awards: {
      podium: [
        {place: 'silver', team: team(204, 'Silberfunken')},
        {place: 'champion', team: team(118, 'Goldkäfer')},
        {place: 'bronze', team: team(331, 'Kupferkessel')},
      ],
      categories: [
        {
          category: 'research',
          nominees: [team(87, 'Mooslabor'), team(118, 'Goldkäfer'), team(204, 'Silberfunken'), team(276, 'Farninsel')],
          winner: team(204, 'Silberfunken'),
        },
        {
          category: 'robotdesign',
          nominees: [team(12, 'Zahnrad & Co.'), team(156, 'Lange Leitung'), team(331, 'Kupferkessel'), team(408, 'Schraubenzieher')],
          winner: team(331, 'Kupferkessel'),
        },
        {
          category: 'core_values',
          nominees: [team(56, 'Brückenbauer'), team(90, 'Hafenlichter'), team(204, 'Silberfunken'), team(315, 'Nachtwache')],
          winner: team(315, 'Nachtwache'),
        },
      ],
      coaching: [team(204, 'Silberfunken')],
      game: [
        {number: 118, name: 'Goldkäfer', place: 1},
        {number: 204, name: 'Silberfunken', place: 2},
        {number: 331, name: 'Kupferkessel', place: 3},
      ],
    },
    game: {
      rounds: [
        {round: 1, label: 'Lauf 1'},
        {round: 2, label: 'Lauf 2'},
        {round: 3, label: 'Lauf 3'},
      ],
      teams: [
        {rank: 1, number: 118, name: 'Goldkäfer', rounds: [{round: 1, points: 280}, {round: 2, points: 310}, {round: 3, points: 260}], best: 310, average: 283.3},
        {rank: 2, number: 204, name: 'Silberfunken', rounds: [{round: 1, points: 240}, {round: 2, points: 255}, {round: 3, points: 290}], best: 290, average: 261.7},
        {rank: 3, number: 331, name: 'Kupferkessel', rounds: [{round: 1, points: 190}, {round: 2, points: 210}, {round: 3, points: 175}], best: 210, average: 191.7},
      ],
    },
  }
}
