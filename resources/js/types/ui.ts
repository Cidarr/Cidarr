export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

export type SelectOption = {
    value: string;
    label: string;
};

export type HardwareEncoderOption = SelectOption & {
    hint: string;
    available: boolean;
};
