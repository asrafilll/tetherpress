import { forwardRef } from 'react';
import * as SelectPrimitive from '@radix-ui/react-select';
import { Check, ChevronDown } from 'lucide-react';
import { cn } from '../../lib/utils';
import { usePortalContainer } from './portal';

// shadcn/ui Select on Radix, styled like the Lembar select boxes.
export const Select = SelectPrimitive.Root;
export const SelectValue = SelectPrimitive.Value;

export const SelectTrigger = forwardRef( function SelectTrigger(
	{ className, children, ...props },
	ref
) {
	return (
		<SelectPrimitive.Trigger
			ref={ ref }
			className={ cn(
				'flex h-9 w-full items-center justify-between gap-2 rounded-lg border border-line bg-white px-3 text-left text-14 font-medium text-ink transition-colors hover:border-[#CDD1D8]',
				'data-[placeholder]:text-ink3 disabled:cursor-not-allowed disabled:opacity-50 [&>span]:truncate',
				className
			) }
			{ ...props }
		>
			{ children }
			<SelectPrimitive.Icon asChild>
				<ChevronDown className="h-4 w-4 text-ink3" aria-hidden="true" />
			</SelectPrimitive.Icon>
		</SelectPrimitive.Trigger>
	);
} );

export const SelectContent = forwardRef( function SelectContent(
	{ className, children, position = 'popper', ...props },
	ref
) {
	const container = usePortalContainer();
	return (
		<SelectPrimitive.Portal container={ container }>
			<SelectPrimitive.Content
				ref={ ref }
				position={ position }
				sideOffset={ 6 }
				className={ cn(
					'relative z-[100000] max-h-[min(360px,var(--radix-select-content-available-height))] min-w-[var(--radix-select-trigger-width)] overflow-hidden rounded-[10px] border border-line bg-white p-1 shadow-pop animate-drop',
					className
				) }
				{ ...props }
			>
				<SelectPrimitive.Viewport className="max-h-[inherit]">
					{ children }
				</SelectPrimitive.Viewport>
			</SelectPrimitive.Content>
		</SelectPrimitive.Portal>
	);
} );

export const SelectItem = forwardRef( function SelectItem(
	{ className, children, ...props },
	ref
) {
	return (
		<SelectPrimitive.Item
			ref={ ref }
			className={ cn(
				'relative flex w-full cursor-pointer select-none items-center rounded-md py-2 pl-3 pr-8 text-14 text-ink outline-none',
				'data-[highlighted]:bg-cordwp-bg data-[state=checked]:font-semibold data-[disabled]:pointer-events-none data-[disabled]:opacity-50',
				className
			) }
			{ ...props }
		>
			<SelectPrimitive.ItemText>{ children }</SelectPrimitive.ItemText>
			<span className="absolute right-2.5 flex h-4 w-4 items-center justify-center">
				<SelectPrimitive.ItemIndicator>
					<Check className="h-4 w-4 text-accent" aria-hidden="true" />
				</SelectPrimitive.ItemIndicator>
			</span>
		</SelectPrimitive.Item>
	);
} );

/**
 * Convenience wrapper: options as [{ value, label }].
 * @param root0
 * @param root0.value
 * @param root0.onValueChange
 * @param root0.options
 * @param root0.label
 * @param root0.className
 * @param root0.placeholder
 */
export function SelectBox( {
	value,
	onValueChange,
	options,
	label,
	className,
	placeholder,
	...props
} ) {
	return (
		<Select value={ value } onValueChange={ onValueChange } { ...props }>
			<SelectTrigger className={ className } aria-label={ label }>
				<SelectValue placeholder={ placeholder } />
			</SelectTrigger>
			<SelectContent>
				{ options.map( ( o ) => (
					<SelectItem key={ o.value } value={ o.value }>
						{ o.label }
					</SelectItem>
				) ) }
			</SelectContent>
		</Select>
	);
}
