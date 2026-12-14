import { forwardRef } from 'react';
import * as TabsPrimitive from '@radix-ui/react-tabs';
import { cn } from '../../lib/utils';

// shadcn/ui Tabs. Used vertically for the Settings side nav.
export const Tabs = TabsPrimitive.Root;

export const TabsList = forwardRef( function TabsList(
	{ className, ...props },
	ref
) {
	return (
		<TabsPrimitive.List
			ref={ ref }
			className={ cn( 'flex', className ) }
			{ ...props }
		/>
	);
} );

export const TabsTrigger = forwardRef( function TabsTrigger(
	{ className, ...props },
	ref
) {
	return (
		<TabsPrimitive.Trigger
			ref={ ref }
			className={ cn(
				'group flex items-center gap-2.5 rounded-lg border border-transparent px-3 py-2 text-14 font-medium text-ink2 transition-colors hover:bg-white/70 hover:text-ink',
				'data-[state=active]:border-line data-[state=active]:bg-white data-[state=active]:font-semibold data-[state=active]:text-ink',
				className
			) }
			{ ...props }
		/>
	);
} );

export const TabsContent = forwardRef( function TabsContent(
	{ className, ...props },
	ref
) {
	return (
		<TabsPrimitive.Content
			ref={ ref }
			className={ cn( 'outline-none', className ) }
			{ ...props }
		/>
	);
} );
