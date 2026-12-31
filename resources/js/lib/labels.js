import { status, urgency } from '../design-tokens';

export const complaintStatus = {
    submitted: status.submitted,
    classified_routed: { bg: '#EEF1F5', fg: '#344054', label: 'Classée et orientée' },
    in_progress: status.inProgress,
    awaiting_customer_info: status.waiting,
    response_sent: { bg: '#E8F0FE', fg: '#1B3F8B', label: "Réponse de l'entreprise" },
    escalated_internal: status.escalated,
    resolved: status.resolved,
    closed_archived: status.closed,
};

export const ethicsStatus = {
    submitted_sealed: { bg: '#F3EEF6', fg: '#3B2A4A', label: 'Reçue et scellée' },
    admissibility_triage: { bg: '#E8F0FE', fg: '#1B3F8B', label: "Examen de recevabilité" },
    internal_investigation: { bg: '#FFF7D6', fg: '#6B5300', label: 'Instruction interne' },
    decision_corrective_action: { bg: '#E6F4EC', fg: '#1D5E3A', label: 'Décision et suites' },
    closed_archived: status.closed,
};

export const urgencyLevels = urgency;

export const roleLabels = {
    agent: 'Agent SAV',
    supervisor: 'Superviseur',
    ethics_officer: 'Référent Éthique',
    executive_auditor: 'Direction / Auditeur',
    tenant_admin: 'Administrateur',
};

export const trackingSteps = [
    { id: 'received', label: 'Reçue' },
    { id: 'in_progress', label: 'En cours de traitement' },
    { id: 'response', label: "Réponse de l'entreprise" },
    { id: 'review', label: 'Réexamen interne' },
    { id: 'resolved', label: 'Résolue' },
];
