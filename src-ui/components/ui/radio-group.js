import { forwardRef } from 'react';
import * as RadioGroupPrimitive from '@radix-ui/react-radio-group';
import { cn } from '../../lib/utils';

// shadcn/ui RadioGroup, used as selectable cards on "Connect an AI".
export const RadioGroup = forwardRef( function RadioGroup(
	{ className, ...props },
	ref
) {
	return (
		<RadioGroupPrimitive.Root
			ref={ ref }
			className={ cn( 'grid gap-4', className ) }
			{ ...props }
		/>
	);
} );

export const RadioCard = forwardRef( function RadioCard(
	{ className, children, ...props },
	ref
) {
	return (
		<RadioGroupPrimitive.Item
			ref={ ref }
			className={ cn(
				'flex flex-col gap-2.5 rounded-xl border border-line bg-white p-5 text-left shadow-card transition-[border-color,box-shadow] duration-150 hover:border-[#C9CDD5]',
				'data-[state=checked]:border-accent data-[state=checked]:shadow-[0_0_0_1px_#3858E9]',
				className
			) }
			{ ...props }
		>
			{ children }
		</RadioGroupPrimitive.Item>
	);
} );
