<script setup lang="ts">
/**
 * Hilfe → So funktioniert der Generator: fixed explanation text (FLOW-1590).
 */
import {RouterLink} from 'vue-router'

defineOptions({name: 'HelpGenerator'})

const sections = [
  {id: 'vorgaben', label: 'Allgemein'},
  {id: 'tagesablauf', label: 'Tagesablauf'},
  {id: 'qualitaet', label: 'Qualität'},
  {id: 'programme', label: 'Integration'},
  {id: 'zeiten', label: 'Zeiten'},
  {id: 'nachmittag', label: 'Nachmittag'},
  {id: 'experten', label: 'Expertenparameter'},
  {id: 'zusatz', label: 'Zusätzliche Aktivitäten'},
  {id: 'nacharbeiten', label: 'Teams und Räume'},
]

const criteria = [
  ['Wechselzeit', 'Jedes Team hat zwischen zwei Aktivitäten genug Zeit.'],
  ['Matten bzw. Tische', 'Jedes Team spielt an möglichst vielen verschiedenen.'],
  ['Andere Teams im Spiel', 'Jedes Team trifft möglichst viele unterschiedliche andere Teams.'],
  ['Testrunde', 'Sie entspricht Runde 1: gleicher Tisch, gleiches anderes Team.'],
  ['Abstand zwischen den Spielen', 'Der Abstand zwischen den Spielen eines Teams ist möglichst gleichmäßig.'],
]

const rework = [
  ['Anzahl Teams', 'Zuordnung der Teams zu den Nummern, Räume, Helfer:innen, Slots'],
  ['Jury-Gruppen, Tische oder Matten', 'Räume für neue Gruppen, fehlende oder überzählige Helfer:innen-Rollen'],
  ['Programme oder deren Zusammenspiel', 'alles oben'],
  ['nur Zeiten, Pausen oder Spielrunden', 'Slots und zusätzliche Aktivitäten'],
]

function jumpTo(id: string) {
  document.getElementById(`generator-${id}`)?.scrollIntoView({behavior: 'smooth', block: 'start'})
}
</script>

<template>
  <div class="p-4 lg:p-6 max-w-3xl generator-help">
    <p class="mb-2">
      <RouterLink to="/plan/help" class="generator-help__link">
        <i class="bi bi-arrow-left" aria-hidden="true"/>
        Hilfe
      </RouterLink>
    </p>
    <h1 class="text-2xl font-bold mb-3">So funktioniert der Generator</h1>
    <p class="mb-4">
      Der Generator baut aus wenigen Angaben den Ablauf für deinen Veranstaltungstag: wer wann wo ist. Änderst du etwas
      auf den Ablauf-Seiten, erzeugt er den Ablauf neu.
    </p>

    <nav class="generator-help__nav" aria-label="Abschnitte">
      <button v-for="section in sections" :key="section.id" type="button" class="glass-chip" @click="jumpTo(section.id)">
        {{ section.label }}
      </button>
    </nav>

    <section id="generator-vorgaben" class="generator-help__section">
      <h2>1. Was du vorgibst</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule" class="generator-help__link">
          <i class="bi bi-sliders2-vertical" aria-hidden="true"/>
          Ablauf → Allgemein
        </RouterLink>
      </p>
      <ul>
        <li><strong>Programme</strong> und <strong>Anzahl Teams</strong> je Programm</li>
        <li><strong>Jury-Gruppen</strong> (bei Explore Gutachter:innen-Gruppen), die gleichzeitig arbeiten</li>
        <li><strong>Matten</strong> bei Future 8+ bzw. <strong>Tische</strong> beim Robot-Game von Challenge</li>
        <li><strong>Nur bei Future:</strong> Anzahl Spielrunden (3 bis 5 nach der Testrunde)</li>
      </ul>
      <p>Alles andere hat passende Standardwerte.</p>
    </section>

    <section id="generator-tagesablauf" class="generator-help__section">
      <h2>2. Wie der Tag entsteht</h2>

      <h3>Future 8+</h3>
      <p>
        Nach Eröffnung und Briefings laufen <strong>Jury und Spiele parallel</strong>: Während einige Teams in der Jury
        sind, spielen andere.
      </p>
      <figure class="generator-help__figure">
        <div class="generator-help__timeline">
          <span class="generator-help__column">Jury</span>
          <span class="generator-help__column">Spiele</span>
          <span class="generator-help__bar">Runde 1</span>
          <span class="generator-help__bar generator-help__bar--test">Testrunde</span>
          <span class="generator-help__bar">Runde 2</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 1</span>
          <span class="generator-help__bar">Runde 3</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 2</span>
          <span class="generator-help__bar">…</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 3 …</span>
        </div>
        <figcaption>Vereinfachte Darstellung, die Zeit läuft von oben nach unten.</figcaption>
      </figure>
      <ul>
        <li>
          Zwei Teams bilden an einem Tisch eine Allianz. Davor gibt es das Allianz-Gespräch, standardmäßig als eigener
          Programmpunkt.
        </li>
        <li>Nach der Testrunde folgen 3 bis 5 Spielrunden. Es können mehr Spielrunden als Jury-Runden sein.</li>
        <li>
          Die Jury-Beratung darf schon kurz vor dem Ende der letzten Spielrunde beginnen. Die Preisverleihung wartet, bis
          die Jury fertig beraten hat und gewechselt ist.
        </li>
      </ul>

      <h3>Explore</h3>
      <ol>
        <li>Eröffnung und Briefings</li>
        <li>Begutachtung in Durchgängen. Gleichzeitig läuft die Ausstellung.</li>
        <li>Beratung der Gutachter:innen</li>
        <li>Preisverleihung</li>
      </ol>
      <p>Explore kann vormittags, nachmittags oder in zwei Gruppen an beiden Zeiten stattfinden.</p>

      <h3>Challenge</h3>
      <p>
        Am Vormittag laufen <strong>Jury und Robot-Game parallel</strong>, mit einer Testrunde und drei Runden. Dazu
        kommen Wechselzeiten und die Mittagspause.
      </p>
      <figure class="generator-help__figure">
        <div class="generator-help__timeline">
          <span class="generator-help__column">Jury</span>
          <span class="generator-help__column">Robot-Game</span>
          <span class="generator-help__bar">Runde 1</span>
          <span class="generator-help__bar generator-help__bar--test">Testrunde</span>
          <span class="generator-help__bar">Runde 2</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 1</span>
          <span class="generator-help__bar">Runde 3</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 2</span>
          <span class="generator-help__bar">…</span>
          <span class="generator-help__bar generator-help__bar--game">Runde 3</span>
        </div>
        <figcaption>Vereinfachte Darstellung, die Zeit läuft von oben nach unten.</figcaption>
      </figure>
      <p>Die Jury-Beratung darf schon kurz vor dem Ende der letzten Robot-Game-Runde beginnen.</p>
    </section>

    <section id="generator-qualitaet" class="generator-help__section">
      <h2>3. Woran ein guter Ablauf gemessen wird</h2>
      <table>
        <thead>
          <tr>
            <th>Kriterium</th>
            <th>Ziel</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in criteria" :key="row[0]">
            <td>{{ row[0] }}</td>
            <td>{{ row[1] }}</td>
          </tr>
        </tbody>
      </table>
      <h3>Wo die Grenzen sind</h3>
      <ul>
        <li>
          Nicht alles lässt sich gleichzeitig erfüllen. Bei Future sind unterschiedliche andere Teams wichtiger als
          unterschiedliche Matten, bei Challenge unterschiedliche Tische wichtiger als unterschiedliche andere Teams.
        </li>
        <li>
          Bei <strong>ungerader Teamzahl</strong> treffen nicht alle Teams so viele unterschiedliche andere Teams wie
          möglich wäre.
        </li>
        <li>
          Eine Jury-Gruppe bewertet <strong>höchstens 6 Teams</strong>. Mehr Teams brauchen mehr Gruppen (höchstens 5).
        </li>
        <li>
          Je Programm sind höchstens 25 Teams vorgesehen. Nicht jede Kombination aus Teams, Gruppen und Matten bzw.
          Tischen ist möglich. FLOW bietet nur die möglichen an.
        </li>
        <li>Mehr Matten oder Tische machen die Runden kürzer, brauchen aber Platz und Helfer:innen.</li>
      </ul>
    </section>

    <section id="generator-programme" class="generator-help__section">
      <h2>4. Wie mehrere Programme zusammenspielen</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule/integration" class="generator-help__link">
          <i class="bi bi-puzzle" aria-hidden="true"/>
          Ablauf → Integration
        </RouterLink>
      </p>
      <h3>Future oder Challenge mit Explore</h3>
      <ul>
        <li><strong>Integriert:</strong> Explore teilt sich Eröffnung bzw. Preisverleihung mit dem großen Programm.</li>
        <li><strong>Unabhängig:</strong> Explore hat eigene Eröffnung und Preisverleihung.</li>
      </ul>
      <h3>Future und Challenge</h3>
      <ul>
        <li>
          <strong>In einem Raum:</strong> Die Spiele laufen nicht gleichzeitig, die Programme wechseln sich ab. Nur die
          Testrunde kann parallel laufen.
        </li>
        <li>
          <strong>In getrennten Räumen:</strong> Jedes Programm hat seinen eigenen Zeitplan. Eröffnung und
          Preisverleihung bleiben gemeinsam.
        </li>
      </ul>
    </section>

    <section id="generator-zeiten" class="generator-help__section">
      <h2>5. Zeiten</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule/times" class="generator-help__link">
          <i class="bi bi-clock" aria-hidden="true"/>
          Ablauf → Zeiten
        </RouterLink>
      </p>
      <p>
        Hier legst du fest, wann die Eröffnung beginnt und wie lange Programmpunkte wie Eröffnung und Preisverleihung
        dauern.
      </p>
      <p>Die übrigen Startzeiten berechnet der Generator selbst. Er plant alles so früh wie möglich.</p>
    </section>

    <section id="generator-nachmittag" class="generator-help__section">
      <h2>6. Nachmittag</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule/afternoon" class="generator-help__link">
          <i class="bi bi-sunset" aria-hidden="true"/>
          Ablauf → Nachmittag
        </RouterLink>
      </p>
      <p>
        Am Nachmittag laufen die Programmpunkte nacheinander und enden mit der Preisverleihung: bei Future die
        Präsentationen, bei Challenge die Präsentationen und die Finalrunden im Robot-Game.
      </p>
      <p>
        Du bestimmst die Reihenfolge und passt die einzelnen Elemente an, zum Beispiel die Anzahl der
        Präsentationen oder die Pausen. Eigene Programmpunkte, die du in diese Reihenfolge einfügst, gehören zum Ablauf
        und verschieben die folgenden Zeiten.
      </p>
    </section>

    <section id="generator-experten" class="generator-help__section">
      <h2>7. Expertenparameter</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule/expert" class="generator-help__link">
          <i class="bi bi-gear-wide-connected" aria-hidden="true"/>
          Ablauf → Expertenparameter
        </RouterLink>
      </p>
      <p>
        <strong>Du musst hier nichts anfassen.</strong> Die voreingestellten Werte haben sich über viele Jahre in der
        Praxis bewährt.
      </p>
      <p>Wenn du feinjustieren möchtest, kannst du sie in sinnvollen Grenzen ändern.</p>
      <ul>
        <li>Jeder Parameter erklärt sich direkt daneben über das Info-Symbol.</li>
        <li>
          Du fragst dich, ob es für deinen Wunsch einen Parameter gibt? Such einfach in der
          <RouterLink to="/plan/help" class="generator-help__link">Hilfe</RouterLink>.
        </li>
      </ul>
    </section>

    <section id="generator-zusatz" class="generator-help__section">
      <h2>8. Zusätzliche Aktivitäten</h2>
      <p class="generator-help__pages">
        <RouterLink to="/plan/schedule/free" class="generator-help__link">
          <i class="bi bi-calendar2-plus" aria-hidden="true"/>
          Freie Blöcke
        </RouterLink>
        <RouterLink to="/plan/schedule/slots" class="generator-help__link">
          <i class="bi bi-grid-3x3-gap" aria-hidden="true"/>
          Slot-Blöcke
        </RouterLink>
      </p>
      <p>
        <strong>Dem Generator sind sie egal. Sie kommen 1:1 in den Plan</strong>, mit genau den Zeiten, die du eingibst.
      </p>
      <p>
        Er verschiebt nichts ihretwegen und prüft nicht, ob sie zum Ablauf passen. Bei Slot-Blöcken zeigt FLOW dir
        Überschneidungen an.
      </p>
      <p>
        <strong>Nach Änderungen am Ablauf prüfe die zusätzlichen Aktivitäten hier nochmal und passe sie bei Bedarf
          an.</strong>
      </p>
    </section>

    <section id="generator-nacharbeiten" class="generator-help__section">
      <h2>9. Teams, Räume und Helfer:innen</h2>
      <p>
        Der Ablauf kennt Teamnummern und Rollen. Namen, Räume und Personen ordnest du selbst zu. Vorhandene Zuordnungen
        bleiben, passen aber nach manchen Änderungen nicht mehr.
      </p>
      <table>
        <thead>
          <tr>
            <th>Wenn du änderst …</th>
            <th>… prüfe</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rework" :key="row[0]">
            <td>{{ row[0] }}</td>
            <td>{{ row[1] }}</td>
          </tr>
        </tbody>
      </table>
      <p>
        Rote Punkte in der Navigation zeigen offene Räume, fehlende oder überzählige Helfer:innen und eine abweichende
        Teamzahl. Zeitliche Konflikte bei Slots siehst du auf der Seite Slot-Blöcke.
      </p>
    </section>

    <p class="generator-help__footer">
      <RouterLink to="/plan/help" class="generator-help__link">Zur Hilfe</RouterLink>
      <RouterLink to="/plan/schedule" class="generator-help__link">
        Zum Ablauf
        <i class="bi bi-arrow-right" aria-hidden="true"/>
      </RouterLink>
    </p>
  </div>
</template>

<style scoped>
.generator-help {
  line-height: 1.5;
}
.generator-help__pages {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  font-size: 0.9375rem;
}
.generator-help__link {
  color: var(--color-accent);
  font-weight: 500;
}
.generator-help__link:hover {
  text-decoration: underline;
}
.generator-help__nav {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-bottom: 1.5rem;
}
.generator-help__nav button {
  cursor: pointer;
}
.generator-help__section {
  margin-bottom: 2rem;
  scroll-margin-top: 1rem;
}
.generator-help__section h2 {
  font-size: 1.25rem;
  font-weight: 700;
  margin-bottom: 0.6rem;
}
.generator-help__section h3 {
  font-size: 1.05rem;
  font-weight: 600;
  margin: 1.1rem 0 0.4rem;
}
.generator-help__section p {
  margin-bottom: 0.6rem;
}
.generator-help__section ul,
.generator-help__section ol {
  margin: 0 0 0.6rem;
  padding-left: 1.25rem;
}
.generator-help__section ul {
  list-style: disc;
}
.generator-help__section ol {
  list-style: decimal;
}
.generator-help__section table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 0.75rem;
  font-size: 0.9375rem;
}
.generator-help__section th,
.generator-help__section td {
  text-align: left;
  vertical-align: top;
  padding: 0.4rem 0.6rem 0.4rem 0;
  border-bottom: 1px solid var(--color-border);
}
.generator-help__figure {
  margin: 0 0 0.75rem;
}
.generator-help__timeline {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.3rem 0.5rem;
  max-width: 24rem;
  margin-bottom: 0.3rem;
}
.generator-help__column {
  text-align: center;
  font-size: 0.875rem;
  font-weight: 600;
}
.generator-help__bar {
  padding: 0.45rem 0.3rem;
  border-radius: 0.4rem;
  text-align: center;
  font-size: 0.8125rem;
  border: 1px solid var(--color-accent);
  background: color-mix(in srgb, var(--color-accent) 22%, #fff);
}
.generator-help__bar--game {
  border-color: var(--color-border);
  background: color-mix(in srgb, var(--color-text) 10%, #fff);
}
.generator-help__bar--test {
  border: 1px dashed var(--color-text-muted);
  background: #fff;
}
.generator-help__figure figcaption {
  font-size: 0.8125rem;
  color: var(--color-text-muted);
}
.generator-help__footer {
  display: flex;
  gap: 1.25rem;
  padding-top: 0.75rem;
  border-top: 1px solid var(--color-border);
}
</style>
