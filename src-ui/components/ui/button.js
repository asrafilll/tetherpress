import { forwardRef } from 'react';
import { Slot } from '@radix-ui/react-slot';
import { cva } from 'class-variance-authority';
import { Loader2 } from 'lucide-react';
import { cn } from '../../lib/utils';

// shadcn/ui Button, with TetherPress variants and sizes from the Lembar kit.
export const buttonVariants = cva(
	'inline-flex shrink-0 select-none items-center justify-center gap-2 whitespace-nowrap border border-transparent font-medium transition-colors duration-150 disabled:pointer-events-none disabled:opacity-50',
	{
		variants: {
			variant: {
				primary:
					'bg-accent text-white hover:bg-accent-hover active:bg-accent-ink',
				secondary:
					'border-border bg-white text-text hover:bg-tp-bg active:bg-chip',
				danger: 'bg-red-bad text-white hover:bg-[#B01414]',
				ghost: 'text-ink3 hover:text-ink hover:bg-chip',
				link: 'border-0 text-accent hover:text-accent-ink hover:underline underline-offset-2 font-semibold',
			},
			size: {
				sm: 'rounded-lg px-3 py-[5px] text-13',
				md: 'rounded-md px-4 py-2 text-14',
				lg: 'rounded-lg px-[18px] py-[9px] text-14',
				xl: 'rounded-lg px-[18px] py-[9px] text-15 font-semibold',
				text: 'border-0 p-0 text-13',
			},
		},
		defaultVariants: { variant: 'secondary', size: 'md' },
	}
);

export const Button = forwardRef( function Button(
	{
		className,
		variant,
		size,
		asChild = false,
		loading = false,
		children,
		disabled,
		...props
	},
	ref
) {
	const Comp = asChild ? Slot : 'button';
	return (
		<Comp
			ref={ ref }
			className={ cn( buttonVariants( { variant, size } ), className ) }
			disabled={ asChild ? undefined : disabled || loading }
			aria-busy={ loading || undefined }
			{ ...( ! asChild && { type: props.type || 'button' } ) }
			{ ...props }
		>
			{ asChild ? (
				children
			) : (
				<>
					{ loading && (
						<Loader2
							className="h-4 w-4 animate-spin"
							aria-hidden="true"
						/>
					) }
					{ children }
				</>
			) }
		</Comp>
	);
} );
