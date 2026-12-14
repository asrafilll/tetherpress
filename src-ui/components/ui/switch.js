import { forwardRef } from 'react';
import * as SwitchPrimitive from '@radix-ui/react-switch';
import { cn } from '../../lib/utils';

// shadcn/ui Switch: 36×20 track, 16px knob (Lembar "Switch / On" and "Switch / Off").
export const Switch = forwardRef( function Switch(
	{ className, ...props },
	ref
) {
	return (
		<SwitchPrimitive.Root
			ref={ ref }
			className={ cn(
				'peer relative inline-flex h-5 w-9 shrink-0 cursor-pointer items-center rounded-full p-0.5 transition-colors duration-200',
				'bg-[#8F95A0] data-[state=checked]:bg-accent disabled:cursor-not-allowed disabled:opacity-50',
				className
			) }
			{ ...props }
		>
			<SwitchPrimitive.Thumb className="pointer-events-none block h-4 w-4 rounded-full bg-white shadow-[0_1px_2px_rgba(0,0,0,0.2)] transition-transform duration-200 data-[state=checked]:translate-x-4 data-[state=unchecked]:translate-x-0" />
		</SwitchPrimitive.Root>
	);
} );
