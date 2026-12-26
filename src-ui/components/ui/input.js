import { forwardRef } from 'react';
import { Search } from 'lucide-react';
import { cn } from '../../lib/utils';

// shadcn/ui Input.
export const Input = forwardRef( function Input(
	{ className, ...props },
	ref
) {
	return (
		<input
			ref={ ref }
			type={ props.type || 'text' }
			className={ cn(
				'h-[40px] w-full rounded-md border border-border bg-white px-3 text-14 text-text transition-colors hover:border-[#C4C7CC] focus-visible:border-accent',
				className
			) }
			{ ...props }
		/>
	);
} );

/** Search box from the Lembar filters row. */
export const SearchInput = forwardRef( function SearchInput(
	{ className, label, ...props },
	ref
) {
	return (
		<div
			className={ cn(
				'cordwp-search flex h-9 items-center gap-2 rounded-lg border border-line bg-white px-3 transition-colors hover:border-[#CDD1D8] focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/20',
				className
			) }
		>
			<Search className="h-4 w-4 text-ink3" aria-hidden="true" />
			<input
				ref={ ref }
				type="search"
				aria-label={ label }
				className="min-w-0 flex-1 text-14 text-ink"
				{ ...props }
			/>
		</div>
	);
} );
