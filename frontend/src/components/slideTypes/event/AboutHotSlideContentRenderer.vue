<script setup lang="ts">
import {imageUrl} from "@/utils/images";

/**
 * What HANDS on TECHNOLOGY does and whom it is looking for. The same for all events.
 * The code leads to https://www.hands-on-technology.org/de/engagement
 *
 * To be updated every season:
 * - children: hands-on-technology.org/de/wirkung, all programs of the last complete season (2025/26: 13,008)
 * - events: first-lego-league.org, "Austragungsorte" (2026/27: 110 regional ones, and the qualifications and the final)
 * - partners: regional partners with an event in FLOW (2026/27: 65)
 */
const FACTS = [
  {number: '13.000', label: 'Kinder und Jugendliche pro Jahr'},
  {number: '110+', label: 'Veranstaltungen in dieser Saison'},
  {number: '65', label: 'regionale Partner'},
];
</script>

<template>
  <div class="about">
    <p class="about__lead">Zusammen mit unseren regionalen Partnern begeistern wir Kinder und Jugendliche für MINT.</p>
    <div class="about__facts">
      <div v-for="fact in FACTS" :key="fact.number" class="about__fact">
        <strong>{{ fact.number }}</strong>
        <span>{{ fact.label }}</span>
      </div>
    </div>
    <div class="about__join">
      <div class="about__call">
        <strong>Mach mit!</strong>
        <p>Wir suchen freiwillige Helfer:innen, Sponsor:innen und alle, die MINT für Kinder voranbringen wollen.</p>
      </div>
      <div class="about__scan">
        <img :src="imageUrl('/flow/hot_engagement_qr.png')" alt="" class="about__code"/>
        <p>So kannst du mitmachen</p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.about {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 2cqh;
  box-sizing: border-box;
  height: 100%;
  padding: 3cqh 3cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.about p {
  margin: 0;
}

.about__lead {
  font-size: min(4.2cqh, 2.4cqw);
  font-weight: 700;
  line-height: 1.3;
}

.about__facts {
  display: flex;
  gap: 1.5cqw;
}

.about__fact {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  padding: 1.2cqh 1.4cqw;
  border-radius: 1.2cqh;
  background: #f1f5f9;
  font-size: min(2.9cqh, 1.65cqw);
  line-height: 1.3;
}

.about__fact strong {
  font-size: min(7.5cqh, 4.3cqw);
  line-height: 1.15;
  color: #ea5b0c;
}

.about__join {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 4cqw;
}

.about__call {
  min-width: 0;
  font-size: min(4.2cqh, 2.4cqw);
  line-height: 1.35;
}

.about__call strong {
  font-size: min(6cqh, 3.4cqw);
  line-height: 1.3;
}

.about__scan {
  --code: min(27cqh, 17cqw);
  flex: none;
  text-align: center;
  font-size: min(2.6cqh, 1.5cqw);
  font-weight: 700;
  line-height: 1.3;
}

.about__code {
  display: block;
  width: var(--code);
  height: var(--code);
  margin: 0 auto;
}

@container (max-aspect-ratio: 1/1) {
  .about {
    padding: 3cqh 4cqw;
    text-align: center;
  }

  .about__lead,
  .about__call {
    font-size: min(2.7cqh, 4.4cqw);
  }

  .about__fact {
    font-size: min(1.8cqh, 2.6cqw);
  }

  .about__fact strong {
    font-size: min(4.2cqh, 6.4cqw);
  }

  .about__join {
    flex-direction: column;
    gap: 2cqh;
  }

  .about__call strong {
    font-size: min(4cqh, 6.4cqw);
  }

  .about__scan {
    --code: min(21cqh, 50cqw);
    font-size: min(2cqh, 3.2cqw);
  }
}
</style>
