export function requestBloodType(request: { blood_type: string; rh_factor: string }): string {
    return `${request.blood_type}${request.rh_factor === 'POSITIVE' ? '+' : '−'}`;
}
