import {markRaw, type Component} from 'vue';
import IconChallenge from '@/components/icons/IconChallenge.vue';
import IconFuture8 from '@/components/icons/IconFuture8.vue';
import {FIRST_PROGRAM_CHALLENGE, FIRST_PROGRAM_FUTURE_8} from '@/utils/tableFieldLabels';

export type SlideTemplate = {
  type: string
  label: string
  icon?: string
  iconComponent?: Component
  /** Offered only if the event has this program. */
  program?: number
};

/** All templates in the order of the dialog "Neue Folie": event, schedule, teams, results, surveys, photos, own content. */
export const SLIDE_TEMPLATES: SlideTemplate[] = [
  {type: 'WelcomeSlideContent', label: 'Herzlich willkommen', icon: 'bi-emoji-smile'},
  {type: 'HostSlideContent', label: 'Euer Gastgeber', icon: 'bi-house-heart'},
  {type: 'PartnersSlideContent', label: 'Unsere Partner', icon: 'bi-hexagon-half'},
  {type: 'AboutHotSlideContent', label: 'Über HANDS on TECHNOLOGY', icon: 'bi-info-circle'},
  {type: 'SeasonSlideContent', label: 'Die Saison', icon: 'bi-stars'},
  {type: 'TeamNumbersSlideContent', label: 'Teams in Zahlen', icon: 'bi-123'},
  {type: 'PublicPlanUpcomingSlideContent', label: 'Jetzt und gleich', icon: 'bi-collection-play'},
  {type: 'PublicPlanNextEventSlideContent', label: 'Nächster Programmpunkt', icon: 'bi-alphabet-uppercase'},
  {type: 'QrPlanSlideContent', label: 'QR-Code zum Online-Zeitplan', icon: 'bi-qr-code'},
  {type: 'QrWifiSlideContent', label: 'QR-Codes für WLAN und Zeitplan', icon: 'bi-wifi'},
  {type: 'TeamsMapSlideContent', label: 'Karte aller Teams', icon: 'bi-geo-alt'},
  {type: 'TeamsTableSlideContent', label: 'Tabelle aller Teams', icon: 'bi-table'},
  {type: 'FutureGameSlideContent', label: 'Spiel-Ergebnisse', iconComponent: markRaw(IconFuture8), program: FIRST_PROGRAM_FUTURE_8},
  {type: 'RobotGameSlideContent', label: 'Robot-Game-Ergebnisse', iconComponent: markRaw(IconChallenge), program: FIRST_PROGRAM_CHALLENGE},
  {type: 'SurveyTeamsSlideContent', label: 'Umfrage für Teams', icon: 'bi-chat-heart', program: FIRST_PROGRAM_FUTURE_8},
  {type: 'SurveyCoachesSlideContent', label: 'Umfrage für Coaches', icon: 'bi-chat-square-text', program: FIRST_PROGRAM_FUTURE_8},
  {type: 'PhotosSlideContent', label: 'Fotos', icon: 'bi-images'},
  {type: 'FabricSlideContent', label: 'Eigener Inhalt', icon: 'bi-pencil-square'},
  {type: 'UrlSlideContent', label: 'Externer Inhalt', icon: 'bi-link-45deg'},
];
