import { cva } from 'class-variance-authority';
import { cn } from '../../lib/utils';

// shadcn/ui Badge with the Lembar kit's tones.
const badgeVariants = cva(
	'inline-flex items-center gap-1.5 whitespace-nowrap rounded-full font-medium',
	{
		variants: {
			tone: {
				neutral: 'bg-[#F0F0F1] text-muted',
				ok: 'bg-t-green text-green-ink',
				warn: 'bg-t-amber text-amber-ink',
				bad: 'bg-red-soft text-red-bad',
				accent: 'bg-accent-soft text-accent-ink',
				chip: 'bg-chip text-ink2',
			},
			size: {
				sm: 'px-2 py-0.5 text-12',
				md: 'px-2.5 py-1 text-12 font-semibold',
			},
		},
		defaultVariants: { tone: 'neutral', size: 'sm' },
	}
);

export function Badge( { className, tone, size, ...props } ) {
	return (
		<span
			className={ cn( badgeVariants( { tone, size } ), className ) }
			{ ...props }
		/>
	);
}
