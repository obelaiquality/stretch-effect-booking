// The ONE place for facts about the studio. The public pages and the JSON-LD both read from here.
//
// A value marked TODO(Ivan) is NOT verified with Ivan. Do not launch the live site until each one is
// confirmed. When you confirm a value, fix it here and delete its line in UNVERIFIED.
import { DEFAULT_PACKAGES, DEFAULT_SETTINGS } from '../data/seed';

export const BUSINESS = {
  name: 'The Stretch Effect',
  owner: 'Ivan Bond',
  service: 'Assisted stretch therapy',

  // TODO(Ivan): street address. Leave it out if you work from home or only do home visits.
  // TODO(Ivan): confirm the neighbourhood. Source: captions on your public Instagram (July, November 2026).
  neighbourhood: 'Protea Heights',
  locality: 'Brackenfell',
  city: 'Cape Town',
  region: 'Western Cape',
  country: 'ZA',
  // TODO(Ivan): the areas you serve (for example Kraaifontein, Durbanville, Kuils River, Bellville).
  areaServed: ['Brackenfell', 'Cape Town'],

  // TODO(Ivan): confirm the number. It is in your public Instagram bio.
  telephone: '+27641173145',
  telephoneDisplay: '+27 64 117 3145',
  whatsappUrl: 'https://wa.me/27641173145',
  // TODO(Ivan): confirm that this is your account.
  instagramUrl: 'https://www.instagram.com/the.stretcheffect.cpt/',

  /** The length that the online booking sells. */
  sessionMinutes: DEFAULT_SETTINGS.sessionMinutes,
  // TODO(Ivan): confirm the lengths you offer (your Instagram, August 2026) and what each costs.
  sessionLengths: [35, 45, 60],
  // TODO(Ivan): confirm the cancellation window.
  cancelFreeHours: DEFAULT_SETTINGS.cancelFreeHours,
  // TODO(Ivan): confirm home visits (your Instagram) and the massage service (your Instagram, November 2026).
  homeVisits: true,
  massage: true,
  // TODO(Ivan): confirm the first-session offer (your Instagram bio).
  firstSessionDiscountPercent: 50,

  // TODO(Ivan): confirm every price. These are the example prices of the demo.
  packages: DEFAULT_PACKAGES,

  // TODO(Ivan): confirm the opening hours. Your Instagram says every day, 09:00 to 21:00. The demo booking
  // calendar has other hours (DEFAULT_SETTINGS.workingHours): set the real ones there too.
  openingHours: [0, 1, 2, 3, 4, 5, 6].map((weekday) => ({ weekday, open: true, start: '09:00', end: '21:00' })),
};

/** The live build prints this list as a warning until it is empty. */
export const UNVERIFIED: string[] = [
  'street address (not set) and neighbourhood',
  'areas served',
  'telephone number',
  'Instagram account',
  'session lengths and cancellation window',
  'home visits and massage',
  'first-session offer',
  'prices',
  'opening hours',
];

/** "35, 45 or 60" */
export const SESSION_LENGTHS = `${BUSINESS.sessionLengths.slice(0, -1).join(', ')} or ${BUSINESS.sessionLengths.at(-1)}`;

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

export interface OpeningRange {
  /** Full English day names, Monday first. */
  days: string[];
  opens: string;
  closes: string;
}

/** Open days with the same times, grouped. Monday comes first. */
export function openingRanges(hours = BUSINESS.openingHours): OpeningRange[] {
  const out: OpeningRange[] = [];
  const mondayFirst = [...hours].sort((a, b) => ((a.weekday + 6) % 7) - ((b.weekday + 6) % 7));
  for (const d of mondayFirst) {
    if (!d.open) continue;
    const same = out.find((r) => r.opens === d.start && r.closes === d.end);
    if (same) same.days.push(DAY_NAMES[d.weekday]);
    else out.push({ days: [DAY_NAMES[d.weekday]], opens: d.start, closes: d.end });
  }
  return out;
}

/** "Monday to Sunday" or "Saturday". */
export function dayRangeLabel(days: string[]): string {
  return days.length > 2 ? `${days[0]} to ${days[days.length - 1]}` : days.join(' and ');
}
