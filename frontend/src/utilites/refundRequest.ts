export const isTerminalRefundFailure = (error: unknown): boolean => {
    const response = (error as {response?: {status?: number; data?: {error_code?: string}}} | null)?.response;
    return response?.status === 422 && response.data?.error_code === 'REFUND_REQUEST_FAILED';
};
