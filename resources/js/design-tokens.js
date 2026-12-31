/**
 * Tokens Tailwind alignés sur les maquettes V1
 * (Design System, page UI/UX V1 · Plateforme B2B de gestion des plaintes).
 * Les tokens sémantiques (urgence, statut, Éthique) sont verrouillés :
 * ils ne suivent jamais la marque du client.
 */

export const cssTokens = {
  brandPrimary: "#0E4D45",
  brandPrimaryHover: "#0B3D36",
  brandOnPrimary: "#FFFFFF",
  brandSecondary: "#C4A35A",
  surfacePage: "#F6F4EF",
  surfaceCard: "#FFFFFF",
  textPrimary: "#14211E",
  textSecondary: "#3E4C48",
  borderDefault: "#D5DDD9",
  ethicsBannerBg: "#3B2A4A",
  ethicsBannerFg: "#FFFFFF",
  ethicsSoft: "#F3EEF6",
};

export const urgency = {
  critical: { bg: "#FDECEC", fg: "#8F1D1D", label: "Critique" },
  high: { bg: "#FFF1E0", fg: "#8A4B00", label: "Haute" },
  normal: { bg: "#E8F0FE", fg: "#1B3F8B", label: "Normale" },
  low: { bg: "#F1F2F4", fg: "#3D4350", label: "Basse" },
};

export const status = {
  submitted: { bg: "#EEF1F5", fg: "#344054", label: "Soumise" },
  inProgress: { bg: "#E8F0FE", fg: "#1B3F8B", label: "En cours de traitement" },
  waiting: { bg: "#FFF7D6", fg: "#6B5300", label: "En attente d'information client" },
  escalated: { bg: "#F1EBFD", fg: "#4C2A85", label: "Escaladée en interne" },
  resolved: { bg: "#E6F4EC", fg: "#1D5E3A", label: "Résolue" },
  closed: { bg: "#E6E8EB", fg: "#3D4350", label: "Clôturée et archivée" },
};

export const foundations = {
  fontSans: 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
  radiusBadge: "4px",
  radiusControl: "8px",
  radiusCard: "12px",
  touchMin: "44px",
  touchEasy: "48px",
  focusRing: "0 0 0 2px #FFFFFF, 0 0 0 4px #14211E",
};

/** À recopier dans tailwind.config.js (theme.extend). */
export const tailwindExtend = {
  colors: {
    brand: {
      DEFAULT: "var(--brand-primary)",
      hover: "var(--brand-primary-hover)",
      on: "var(--brand-on-primary)",
      secondary: "var(--brand-secondary)",
    },
    ethics: {
      DEFAULT: "var(--ethics-banner-bg)",
      soft: "var(--ethics-soft)",
    },
    page: "var(--surface-page)",
    card: "var(--surface-card)",
    ink: "var(--text-primary)",
    muted: "var(--text-secondary)",
    line: "var(--border-default)",
  },
  minHeight: { touch: "var(--touch-min)", easy: "var(--touch-easy)" },
  borderRadius: {
    badge: "var(--radius-badge)",
    control: "var(--radius-control)",
    card: "var(--radius-card)",
  },
  fontFamily: { sans: "var(--font-sans)" },
};

export const screensV1 = [
  { id: 1, page: "Portal/Depot", title: "Portail Plaignant mobile" },
  { id: 2, page: "Portal/Confirmation", title: "Confirmation et carte clé de suivi" },
  { id: 3, page: "Portal/Suivi", title: "Suivi Plaignant, contestation avant clôture" },
  { id: 4, page: "Backoffice/Sav", title: "Back-office SAV, fiche dossier 2 colonnes" },
  { id: 5, page: "Ethics/Espace", title: "Espace Éthique et conformité" },
];

export const formOrderV1 = [
  { step: 1, name: "Votre demande", fields: ["nature", "company", "place", "place_free", "event_date"] },
  { step: 2, name: "Les faits", fields: ["voice_note", "what", "where", "impact", "proofs"] },
  { step: 3, name: "Identité", fields: ["mode", "name", "email", "phone"] },
  { step: 4, name: "Vérification", fields: ["summary"] },
];
