// The studio's shared parts (work package 3). Every studio screen builds on
// these; see them all, in every state, at /studio/reference.
export { ActionBar } from './action-bar';
export type { ActionBarProps } from './action-bar';
export { ConfirmDialog } from './confirm-dialog';
export type { ConfirmDialogProps } from './confirm-dialog';
export { CoverPicture } from './cover-picture';
export { EmptyState } from './empty-state';
export type { EmptyStateProps } from './empty-state';
export { Field } from './field';
export type { FieldProps } from './field';
export { ItemList, ItemListRow } from './item-list';
export type { ItemListProps, ItemListRowProps } from './item-list';
export { PageHeader } from './page-header';
export type { PageHeaderProps } from './page-header';
export { PieceFlag } from './piece-flag';
export type { PieceFlagKind, PieceFlagProps } from './piece-flag';
export { SaveState, saveStatusLabels } from './save-state';
export type { SaveStateProps, SaveStatus } from './save-state';
export { StatusLabel } from './status-label';
export type { StatusLabelProps, StudioStatus } from './status-label';
export {
    showUndoMessage,
    UndoMessage,
    UNDO_MESSAGE_DURATION,
} from './undo-message';
export type { ShowUndoMessageOptions, UndoMessageProps } from './undo-message';
