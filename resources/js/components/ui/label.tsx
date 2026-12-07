import * as React from 'react';

import { cn } from '@/lib/utils';

const Label = React.forwardRef<HTMLLabelElement, React.LabelHTMLAttributes<HTMLLabelElement>>(({ className, ...props }, ref) => (
    <label ref={ref} className={cn('text-base-content text-sm leading-none font-medium capitalize', className)} {...props} />
));
Label.displayName = 'Label';

export { Label };
