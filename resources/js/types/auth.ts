export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type StudioRole = 'owner' | 'administrator' | 'editor';

/**
 * What the signed-in person may do (App\Enums\StudioPermission). The menu
 * reflects these; the server enforces them.
 */
export type StudioPermissions = {
    useStudio: boolean;
    manageArtwork: boolean;
    managePages: boolean;
    manageSiteSettings: boolean;
    managePeople: boolean;
    viewActivity: boolean;
    manageInquiries: boolean;
    manageOrders: boolean;
};

export type Auth = {
    user: User;
    role: StudioRole | null;
    /** The role in words: "Administrator". */
    roleLabel: string | null;
    permissions: StudioPermissions;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
