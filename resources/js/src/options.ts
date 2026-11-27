// Options passed to mountDesigner() (callbacks instead of URLs).
import type { DesignerOptions } from './types';

let current: DesignerOptions = {};
export function setOptions(o: DesignerOptions) { current = o ?? {}; }
export function options(): DesignerOptions { return current; }
