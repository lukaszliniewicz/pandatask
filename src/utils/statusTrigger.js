// A task's status control, in a row, card or dialog. Found by a data
// attribute rather than its accessible name, so a wording change can never
// break focus return again (I-05 renamed it from "Change status. Current
// status: …" to "Status: …. Change status").
export const STATUS_TRIGGER = 'button[data-status-trigger]';
