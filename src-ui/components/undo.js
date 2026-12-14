import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { api, errorMessage } from '../lib/api';
import { useRouter } from '../lib/router';
import { ConfirmDialog } from './ui/alert-dialog';
import { notify } from './ui/toast';
import { Badge } from './ui/badge';
import { Button } from './ui/button';

/**
 * What undo will do, in one sentence for the confirm dialog.
 * @param item
 * @param supportsRedo
 */
export function undoSentence( item, supportsRedo ) {
	const app = item.app?.name || __( 'the AI app', 'tetherpress' );
	if ( item.is_undo ) {
		return __(
			'The change that was undone is made again, the way the AI app first made it.',
			'tetherpress'
		);
	}
	const obj = item.object;
	let text;
	if ( obj && item.icon === 'create' ) {
		text = sprintf(
			/* translators: 1: post type, 2: title. */ __(
				'The %1$s “%2$s” moves to the trash. You can restore it from the trash later.',
				'tetherpress'
			),
			obj.type,
			obj.title
		);
	} else if ( obj ) {
		text = sprintf(
			/* translators: 1: post type, 2: title, 3: app name, 4: time. */ __(
				'The %1$s “%2$s” goes back to how it was before %3$s edited it at %4$s.',
				'tetherpress'
			),
			obj.type,
			obj.title,
			app,
			item.when
		);
	} else {
		text = sprintf(
			/* translators: 1: app name, 2: time. */ __(
				'This goes back to how it was before %1$s changed it at %2$s.',
				'tetherpress'
			),
			app,
			item.when
		);
	}
	if ( supportsRedo ) {
		text +=
			' ' + __( 'You can redo it later from Activity.', 'tetherpress' );
	}
	return text;
}

/**
 * Undo with a confirm modal, a toast, and Redo when the journal supports it.
 * Returns { ask(item), dialog } — render `dialog` once in the page.
 * @param root0
 * @param root0.onChanged
 * @param root0.supportsRedo
 */
export function useUndo( { onChanged, supportsRedo } ) {
	const [ item, setItem ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const { navigate } = useRouter();

	const redo = ( id, redoId ) =>
		api( `/changes/${ id }/redo`, {
			method: 'POST',
			data: { redo_id: redoId },
		} )
			.then( () => {
				notify.success( __( 'Change redone.', 'tetherpress' ) );
				onChanged?.();
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) );

	const run = ( target, opts = {} ) => {
		setBusy( true );
		return api( `/changes/${ target.id }/undo`, {
			method: 'POST',
			data: opts,
		} )
			.then( ( res ) => {
				const title = res?.title || target.object?.title;
				const message = target.is_undo
					? __( 'Change redone.', 'tetherpress' )
					: title
					? /* translators: %s: title. */ sprintf(
							__(
								'Change undone. “%s” is restored.',
								'tetherpress'
							),
							title
					  )
					: __( 'Change undone.', 'tetherpress' );
				notify.success(
					message,
					res?.redo_id && ! target.is_undo
						? {
								label: __( 'Redo', 'tetherpress' ),
								onClick: () => redo( target.id, res.redo_id ),
						  }
						: undefined
				);
				setItem( null );
				onChanged?.();
				return res;
			} )
			.catch( ( e ) => {
				setItem( null );
				if ( e?.code === 'tetherpress_conflict' ) {
					notify.error(
						__(
							'Someone edited this after the AI app. Check what changed before you undo.',
							'tetherpress'
						)
					);
					navigate( `/activity/${ target.id }` );
					return;
				}
				notify.error( errorMessage( e ) );
			} )
			.finally( () => setBusy( false ) );
	};

	const dialog = (
		<ConfirmDialog
			open={ !! item }
			onOpenChange={ ( v ) => ! v && setItem( null ) }
			title={
				item?.is_undo
					? __( 'Redo this change?', 'tetherpress' )
					: __( 'Undo this change?', 'tetherpress' )
			}
			confirmLabel={
				item?.is_undo
					? __( 'Redo change', 'tetherpress' )
					: __( 'Undo change', 'tetherpress' )
			}
			busy={ busy }
			onConfirm={ () => run( item ) }
		>
			{ item ? undoSentence( item, supportsRedo ) : '' }
		</ConfirmDialog>
	);

	return { ask: setItem, run, dialog, busy };
}

/**
 * The right-hand action for a change row: Undo button or a status badge.
 * @param root0
 * @param root0.item
 * @param root0.onUndo
 * @param root0.failedTone
 */
export function RowAction( { item, onUndo, failedTone = 'neutral' } ) {
	if ( item.kind === 'failed' ) {
		return (
			<Badge tone={ failedTone }>{ __( 'Failed', 'tetherpress' ) }</Badge>
		);
	}
	if ( item.kind === 'no_undo' ) {
		return <Badge>{ __( 'No undo', 'tetherpress' ) }</Badge>;
	}
	if ( item.kind === 'read' ) {
		return <Badge>{ __( 'Read', 'tetherpress' ) }</Badge>;
	}
	if ( item.undone ) {
		return (
			<Badge>
				{ item.is_undo
					? __( 'Redone', 'tetherpress' )
					: __( 'Undone', 'tetherpress' ) }
			</Badge>
		);
	}
	if ( ! item.can_undo ) {
		return null;
	}
	return (
		<Button
			size="sm"
			variant="secondary"
			onClick={ ( e ) => {
				e.preventDefault();
				e.stopPropagation();
				onUndo( item );
			} }
			aria-label={
				item.is_undo
					? sprintf(
							/* translators: %s: change title. */ __(
								'Redo: %s',
								'tetherpress'
							),
							item.title
					  )
					: sprintf(
							/* translators: %s: change title. */ __(
								'Undo: %s',
								'tetherpress'
							),
							item.title
					  )
			}
		>
			{ item.is_undo
				? __( 'Redo', 'tetherpress' )
				: __( 'Undo', 'tetherpress' ) }
		</Button>
	);
}
