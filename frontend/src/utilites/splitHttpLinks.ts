export const splitHttpLinks = (text: string): {text: string; url?: string}[] =>
    text.split(/(https?:\/\/[^\s<>"']*[^\s<>"'.,;:!?)}\]])/gi).filter(Boolean).map(part => {
        try {
            const url = new URL(part);
            if (url.protocol === 'http:' || url.protocol === 'https:') {
                return {text: part, url: part};
            }
        } catch {
            return {text: part};
        }
        return {text: part};
    });
