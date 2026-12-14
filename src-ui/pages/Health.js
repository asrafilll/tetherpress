import { useState } from 'react';
import { __, sprintf, _n } from '@wordpress/i18n';
import { CircleCheck, TriangleAlert, CircleAlert } from 'lucide-react';
import { api, errorMessage } from '../lib/api';
import { useData } from '../lib/useData';
import { cn, num } from '../lib/utils';
import { Card, ErrorState, PageHead, Page } from '../components/common';
import { Button } from '../components/ui/button';
import { Skeleton } from '../components/ui/skeleton';
import { notify } from '../components/ui/toast';

function Ring( { passed, total, color } ) {
	const r = 32.4;
	const c = 2 * Math.PI * r;
	const share = total ? passed / total : 0;
	return (
		<div className="relative h-[72px] w-[72px] shrink-0" role="img" aria-label={ sprintf( /* translators: 1: passed, 2: total. */ __( '%1$s of %2$s checks passed', 'tetherpress' ), passed, total ) }>
			<svg viewBox="0 0 72 72" className="h-[72px] w-[72px] -rotate-90" aria-hidden="true">
				<circle cx="36" cy="36" r={ r } fill="none" stroke="#F1F2F4" strokeWidth="7.2" />
				<circle cx="36" cy="36" r={ r } fill="none" stroke={ color } strokeWidth="7.2" strokeDasharray={ `${ c * share } ${ c }` } className="transition-[stroke-dasharray] duration-500" />
			</svg>
			<span className="absolute inset-0 flex items-center justify-center font-display text-18 font-bold text-ink">
				{ passed }/{ total }
			</span>
		</div>
	);
}

export default function Health() {
	const { data, error, loading, reload, setData } = useData( '/health' );
	const [ running, setRunning ] = useState( false );
	const [ fixing, setFixing ] = useState( null );

	const runAgain = () => {
		setRunning( true );
		api( '/health', { query: { fresh: 1 } } )
			.then( ( next ) => {
				setData( next );
				notify.success( next.passed === next.total ? __( 'Checked again. Everything works.', 'tetherpress' ) : __( 'Checked again.', 'tetherpress' ) );
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => setRunning( false ) );
	};

	const fix = ( check ) => {
		setFixing( check.id );
		api( `/health/fix/${ check.id }`, { method: 'POST' } )
			.then( ( next ) => {
				setData( next );
				/* translators: %s: problem title. */
				notify.success( sprintf( __( 'Fixed: %s', 'tetherpress' ), check.title ) );
			} )
			.catch( ( e ) => notify.error( errorMessage( e ) ) )
			.finally( () => setFixing( null ) );
	};

	const head = (
		<PageHead
			title={ __( 'Health check', 'tetherpress' ) }
			subtitle={ __( 'Makes sure AI apps can reach your site and every change is saved.', 'tetherpress' ) }
			actions={
				<Button size="lg" loading={ running } onClick={ runAgain } disabled={ ! data }>
					{ __( 'Run again', 'tetherpress' ) }
				</Button>
			}
		/>
	);

	if ( loading && ! data ) {
		return (
			<Page className="gap-5">
				{ head }
				<Card className="flex items-center gap-5 p-6" aria-busy="true">
					<Skeleton className="h-[72px] w-[72px] rounded-full" />
					<div className="flex flex-1 flex-col gap-2">
						<Skeleton className="h-5 w-48" />
						<Skeleton className="h-4 w-2/3" />
					</div>
				</Card>
			</Page>
		);
	}
	if ( error && ! data ) {
		return (
			<Page className="gap-5">
				{ head }
				<ErrorState message={ error } onRetry={ () => reload() } />
			</Page>
		);
	}

	const issues = data.checks.filter( ( c ) => c.status !== 'ok' );
	const passed = data.checks.filter( ( c ) => c.status === 'ok' );
	const failing = issues.some( ( c ) => c.status === 'fail' );
	const color = ! issues.length ? '#1A9F4B' : failing ? '#C62828' : '#E0A030';

	return (
		<Page className="gap-5">
			{ head }
			<Card className="flex items-center gap-5 p-6 max-sm:flex-col max-sm:items-start">
				<Ring passed={ data.passed } total={ data.total } color={ color } />
				<div className="flex min-w-0 flex-1 flex-col gap-1">
					<h2 className="font-display text-20 font-bold text-ink">
						{ issues.length ? sprintf( /* translators: %s: number. */ _n( '%s thing needs a look', '%s things need a look', issues.length, 'tetherpress' ), num( issues.length ) ) : __( 'Everything works', 'tetherpress' ) }
					</h2>
					<p className="text-14 leading-[1.5] text-ink2">
						{ issues.length ? __( 'Some AI apps may not connect until these are fixed.', 'tetherpress' ) : __( 'AI apps can reach your site and every change is saved.', 'tetherpress' ) }
					</p>
					<p className="text-12 text-ink3">{ /* translators: %s: when, e.g. "today at 14:45". */ sprintf( __( 'Checked %s', 'tetherpress' ), data.checked_at.charAt( 0 ).toLowerCase() + data.checked_at.slice( 1 ) ) }</p>
				</div>
			</Card>

			{ issues.length > 0 && (
				<ul className="grid grid-cols-2 gap-4 max-lg:grid-cols-1">
					{ issues.map( ( c ) => (
						<Card as="li" key={ c.id } className={ cn( 'flex flex-col gap-3 p-5', c.status === 'fail' ? 'border-red-line' : 'border-amber-line' ) }>
							<div className="flex items-center gap-2.5">
								<span className={ cn( 'flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-lg', c.status === 'fail' ? 'bg-t-red text-red-ink' : 'bg-t-amber text-amber-ink' ) } aria-hidden="true">
									{ c.status === 'fail' ? <CircleAlert className="h-[15px] w-[15px]" /> : <TriangleAlert className="h-[15px] w-[15px]" /> }
								</span>
								<h3 className="font-display text-15 font-bold text-ink">{ c.title }</h3>
							</div>
							{ c.detail && <p className="text-13 leading-[1.5] text-ink2">{ c.detail }</p> }
							{ ( c.fix || c.help ) && (
								<div>
									{ c.fix ? (
										<Button size="sm" variant="primary" className="font-semibold" loading={ fixing === c.id } onClick={ () => fix( c ) }>
											{ __( 'Fix it for me', 'tetherpress' ) }
										</Button>
									) : (
										<Button size="sm" asChild>
											<a href={ c.help } target="_blank" rel="noreferrer">
												{ __( 'Show me how', 'tetherpress' ) }
											</a>
										</Button>
									) }
								</div>
							) }
						</Card>
					) ) }
				</ul>
			) }

			{ passed.length > 0 && (
				<Card as="ul" className="px-5 py-1.5">
					{ passed.map( ( c ) => (
						<li key={ c.id } className="flex items-center gap-2.5 py-[11px]">
							<CircleCheck className="h-4 w-4 text-green-dot" aria-hidden="true" />
							<span className="text-14 font-medium text-ink">{ c.title }</span>
						</li>
					) ) }
				</Card>
			) }
		</Page>
	);
}
