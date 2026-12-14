import { toast as sonner, Toaster as SonnerToaster } from 'sonner';
import { CircleCheck, CircleAlert, X } from 'lucide-react';
import { __ } from '@wordpress/i18n';

// Toasts (sonner, as in shadcn/ui), styled like the Lembar "Toast" frame.
export function Toaster() {
	return (
		<SonnerToaster
			position="bottom-right"
			offset={ 30 }
			gap={ 10 }
			visibleToasts={ 4 }
			toastOptions={ { unstyled: true } }
		/>
	);
}

function Card( { id, tone, message, action } ) {
	const Icon = tone === 'error' ? CircleAlert : CircleCheck;
	return (
		<div
			role={ tone === 'error' ? 'alert' : 'status' }
			className="pointer-events-auto flex w-[min(360px,calc(100vw-32px))] items-center gap-2.5 rounded-[10px] bg-toast px-4 py-3 shadow-toast"
		>
			<Icon
				className={
					tone === 'error'
						? 'h-4 w-4 text-[#FF8A8A]'
						: 'h-4 w-4 text-[#4AB866]'
				}
				aria-hidden="true"
			/>
			<p className="flex-1 text-14 leading-[1.4] text-white">
				{ message }
			</p>
			{ action && (
				<button
					type="button"
					className="rounded px-1 text-14 font-semibold text-[#9DB0FF] hover:text-white"
					onClick={ () => {
						sonner.dismiss( id );
						action.onClick();
					} }
				>
					{ action.label }
				</button>
			) }
			<button
				type="button"
				className="rounded p-0.5 text-[#A7AAAD] hover:text-white"
				aria-label={ __( 'Close', 'tetherpress' ) }
				onClick={ () => sonner.dismiss( id ) }
			>
				<X className="h-3.5 w-3.5" aria-hidden="true" />
			</button>
		</div>
	);
}

export const notify = {
	success( message, action ) {
		return sonner.custom(
			( id ) => (
				<Card
					id={ id }
					tone="success"
					message={ message }
					action={ action }
				/>
			),
			{ duration: action ? 8000 : 4000 }
		);
	},
	error( message ) {
		return sonner.custom(
			( id ) => <Card id={ id } tone="error" message={ message } />,
			{ duration: 7000 }
		);
	},
};
