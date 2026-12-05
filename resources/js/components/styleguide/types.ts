import type { ComponentType } from 'react';

export type StyleguideSection = {
    /** Anchor id; unique, kebab-case. */
    id: string;
    title: string;
    /** One line under the title, optional. */
    description?: string;
    /** Rendered inside the active theme. Takes no props. */
    component: ComponentType;
};
