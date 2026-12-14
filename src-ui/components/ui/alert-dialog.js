import * as AlertDialogPrimitive from '@radix-ui/react-alert-dialog';
import { __ } from '@wordpress/i18n';
import { Button } from './button';
import { usePortalContainer } from './portal';

/**
 * shadcn/ui AlertDialog, used for every confirmation (Lembar "Overlay" + "Modal").
 * The confirm button shows a spinner while the action runs and the dialog stays
 * open until it finishes, so people see the result.
 * @param root0
 * @param root0.open
 * @param root0.onOpenChange
 * @param root0.title
 * @param root0.children
 * @param root0.confirmLabel
 * @param root0.cancelLabel
 * @param root0.onConfirm
 * @param root0.busy
 * @param root0.tone
 */
export function ConfirmDialog( {
	open,
	onOpenChange,
	title,
	children,
	confirmLabel,
	cancelLabel,
	onConfirm,
	busy = false,
	tone = 'primary',
} ) {
	const container = usePortalContainer();
	return (
		<AlertDialogPrimitive.Root
			open={ open }
			onOpenChange={ ( v ) => ! busy && onOpenChange( v ) }
		>
			<AlertDialogPrimitive.Portal container={ container }>
				<AlertDialogPrimitive.Overlay className="fixed inset-0 z-[100000] bg-[#1E1E1E66] animate-fade-in" />
				<AlertDialogPrimitive.Content className="fixed left-1/2 top-1/2 z-[100001] flex w-[calc(100vw-32px)] max-w-[460px] -translate-x-1/2 -translate-y-1/2 flex-col gap-4 rounded-[10px] bg-white p-7 shadow-modal animate-pop-in">
					<AlertDialogPrimitive.Title className="text-18 font-semibold text-text">
						{ title }
					</AlertDialogPrimitive.Title>
					<AlertDialogPrimitive.Description className="text-14 leading-[1.5] text-muted">
						{ children }
					</AlertDialogPrimitive.Description>
					<div className="flex flex-wrap justify-end gap-3">
						<AlertDialogPrimitive.Cancel asChild>
							<Button variant="secondary" disabled={ busy }>
								{ cancelLabel || __( 'Cancel', 'tetherpress' ) }
							</Button>
						</AlertDialogPrimitive.Cancel>
						<Button
							variant={ tone }
							loading={ busy }
							onClick={ ( e ) => {
								e.preventDefault();
								onConfirm();
							} }
						>
							{ confirmLabel }
						</Button>
					</div>
				</AlertDialogPrimitive.Content>
			</AlertDialogPrimitive.Portal>
		</AlertDialogPrimitive.Root>
	);
}
