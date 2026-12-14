export const PUBLIC_FILES: string[];
export function checkBuild(mode: 'demo' | 'live', read: (file: string) => string | null): string[];
