export interface User {
    id: number;
    name: string;
    email: string;
    // Optional avatar URL for user profile images
    avatar?: string;
    email_verified_at?: string;
    must_verify_email?: boolean;
    // Only sent by /api/me
    two_factor_enabled?: boolean;
    // Only sent by /api/me; false until a social-login account sets its first password
    has_password?: boolean;
    created_at: string;
    updated_at: string;
}
