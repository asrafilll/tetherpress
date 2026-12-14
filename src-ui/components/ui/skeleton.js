import { cn } from '../../lib/utils';

// shadcn/ui Skeleton.
export function Skeleton( { className, ...props } ) {
	return (
		<div
			aria-hidden="true"
			className={ cn(
				'animate-skeleton rounded-md bg-[#EDEEF1]',
				className
			) }
			{ ...props }
		/>
	);
}
