<script setup lang="ts">
import {imageUrl} from "@/utils/images";

/** Who HANDS on TECHNOLOGY is. The same for all events; the code leads to https://www.hands-on-technology.org */
const FACTS = [
  {number: 'Seit 2002', label: 'Leidenschaft für MINT'},
  {number: '70+', label: 'Regionalpartner:innen'},
  {number: '185.000+', label: 'Kinder und Jugendliche'},
];
</script>

<template>
  <div class="about">
    <div class="about__main">
      <img :src="imageUrl('/flow/hot.png')" alt="HANDS on TECHNOLOGY" class="about__logo"/>
      <p class="about__text">
        Der gemeinnützige Verein organisiert die <i>FIRST</i> LEGO League in Deutschland, Österreich und der Schweiz.
      </p>
      <div class="about__facts">
        <div v-for="fact in FACTS" :key="fact.number" class="about__fact">
          <strong>{{ fact.number }}</strong>
          <span>{{ fact.label }}</span>
        </div>
      </div>
    </div>
    <div class="about__scan">
      <img :src="imageUrl('/flow/hot_website_qr.png')" alt="" class="about__code"/>
      <p class="about__hint">Mehr erfahren</p>
      <p class="about__address">hands-on-technology.org</p>
    </div>
  </div>
</template>

<style scoped>
.about {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4cqw;
  box-sizing: border-box;
  height: 100%;
  padding: 3cqh 4cqw;
  border-radius: 1.6cqh;
  background: rgba(255, 255, 255, 0.95);
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
}

.about p {
  margin: 0;
}

.about__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 3cqh;
  min-width: 0;
}

/* The image has a white margin of its own. */
.about__logo {
  align-self: flex-start;
  height: 17cqh;
  margin-left: -0.7cqh;
}

.about__text {
  font-size: min(4.6cqh, 2.6cqw);
  line-height: 1.35;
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
  padding: 1.8cqh 1.4cqw;
  border-radius: 1.2cqh;
  background: #f1f5f9;
  font-size: min(2.7cqh, 1.5cqw);
  line-height: 1.3;
}

.about__fact strong {
  font-size: min(6cqh, 3.4cqw);
  line-height: 1.2;
  color: #ea5b0c;
}

.about__scan {
  --code: min(42cqh, 25cqw);
  flex: none;
  width: var(--code);
  text-align: center;
}

.about__code {
  display: block;
  width: var(--code);
  height: var(--code);
}

.about__hint {
  font-size: calc(var(--code) * 0.09);
  font-weight: 700;
  line-height: 1.3;
}

.about__address {
  font-size: calc(var(--code) * 0.07);
  line-height: 1.4;
  color: #334155;
}

@container (max-aspect-ratio: 1/1) {
  .about {
    flex-direction: column;
    gap: 3cqh;
  }

  .about__main {
    flex: none;
    width: 100%;
    text-align: center;
  }

  .about__logo {
    align-self: center;
    height: auto;
    width: min(56cqw, 32cqh);
    margin-left: 0;
  }

  .about__text {
    font-size: min(2.8cqh, 4.2cqw);
  }

  .about__fact {
    font-size: min(1.8cqh, 2.5cqw);
  }

  .about__fact strong {
    font-size: min(3.8cqh, 5cqw);
  }

  .about__scan {
    --code: min(21cqh, 50cqw);
  }
}
</style>
