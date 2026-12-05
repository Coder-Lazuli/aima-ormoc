import { faqs as helpFaqs } from '../../content/donor-help.json';

export interface BloodDrive {
    readonly id: string;
    readonly venue: string;
    readonly start_time: string;
    readonly end_time: string;
    readonly facility_name: string;
}

export type FacilityKind = 'Blood Bank' | 'Blood Station' | 'Hospital';

export interface Facility {
    readonly id: string;
    readonly name: string;
    readonly kind: FacilityKind;
    readonly address: string;
    readonly work_days_and_hrs: string;
    readonly open_now: boolean;
    readonly phone: string;
    readonly maps_query: string;
}

export interface CommunityImageSlot {
    readonly url: string;
    readonly alt?: string;
    readonly title?: string;
    readonly caption?: string;
}

export interface Researcher {
    readonly name: string;
    readonly role: string;
    readonly affiliation: string;
}

export interface FaqItem {
    readonly id: string;
    readonly question: string;
    readonly answer: string;
    readonly category: 'Eligibility' | 'Donation Process' | 'Safety & Health' | 'Donor Accounts';
}

export const NOW: Date = new Date('2026-09-07T11:30:00');

function iso(daysFromNow: number, hour: number, minute: number = 0): string {
    const d = new Date(NOW);
    d.setDate(d.getDate() + daysFromNow);
    d.setHours(hour, minute, 0, 0);
    return d.toISOString();
}

const bloodDrives: readonly BloodDrive[] = [
    { id: 'd1', venue: 'Barangay Ipil Covered Court', start_time: iso(0, 8), end_time: iso(0, 15), facility_name: 'Ormoc City Blood Bank' },
    {
        id: 'd2',
        venue: 'Barangay Linao Community Center',
        start_time: iso(0, 13),
        end_time: iso(0, 18),
        facility_name: 'Western Leyte Blood Station',
    },
    { id: 'd3', venue: 'Barangay Cogon Multi-Purpose Hall', start_time: iso(1, 9), end_time: iso(1, 16), facility_name: 'Ormoc City Blood Bank' },
    { id: 'd4', venue: 'Barangay San Isidro Gymnasium', start_time: iso(3, 8), end_time: iso(3, 14), facility_name: 'Eastern Leyte Blood Station' },
    { id: 'd5', venue: 'Barangay Libertad Plaza', start_time: iso(6, 10), end_time: iso(6, 17), facility_name: 'Ormoc City Blood Bank' },
    {
        id: 'd6',
        venue: 'Barangay Alegria Activity Center',
        start_time: iso(9, 9),
        end_time: iso(9, 15),
        facility_name: 'Western Leyte Blood Station',
    },
];

const facilities: readonly Facility[] = [
    {
        id: 'f1',
        name: 'Ormoc City Blood Bank',
        kind: 'Blood Bank',
        address: 'Brgy. Ipil, Ormoc City, Leyte',
        work_days_and_hrs: 'Mon–Fri · 8:00 AM – 5:00 PM',
        open_now: true,
        phone: '+63 900 000 0001',
        maps_query: 'Ormoc City Blood Bank, Ormoc City, Leyte',
    },
    {
        id: 'f2',
        name: 'Western Leyte Blood Station',
        kind: 'Blood Station',
        address: 'Brgy. Linao, Ormoc City, Leyte',
        work_days_and_hrs: 'Mon–Sat · 7:00 AM – 6:00 PM',
        open_now: true,
        phone: '+63 900 000 0002',
        maps_query: 'Western Leyte Blood Station, Ormoc City, Leyte',
    },
    {
        id: 'f3',
        name: 'Eastern Leyte Blood Station',
        kind: 'Blood Station',
        address: 'Brgy. Cogon, Ormoc City, Leyte',
        work_days_and_hrs: 'Tue–Sat · 8:00 AM – 4:00 PM',
        open_now: false,
        phone: '+63 900 000 0003',
        maps_query: 'Eastern Leyte Blood Station, Ormoc City, Leyte',
    },
    {
        id: 'f4',
        name: 'North Ormoc Blood Bank',
        kind: 'Blood Bank',
        address: 'Brgy. San Isidro, Ormoc City, Leyte',
        work_days_and_hrs: 'Mon–Fri · 9:00 AM – 5:00 PM',
        open_now: true,
        phone: '+63 900 000 0004',
        maps_query: 'North Ormoc Blood Bank, Ormoc City, Leyte',
    },
    {
        id: 'f5',
        name: 'South Leyte Blood Station',
        kind: 'Blood Station',
        address: 'Brgy. Libertad, Ormoc City, Leyte',
        work_days_and_hrs: 'Wed–Sun · 8:00 AM – 3:00 PM',
        open_now: false,
        phone: '+63 900 000 0005',
        maps_query: 'South Leyte Blood Station, Ormoc City, Leyte',
    },
    {
        id: 'f6',
        name: 'Ormoc General Blood Bank',
        kind: 'Blood Bank',
        address: 'Brgy. Alegria, Ormoc City, Leyte',
        work_days_and_hrs: 'Mon–Sat · 8:00 AM – 5:00 PM',
        open_now: true,
        phone: '+63 900 000 0006',
        maps_query: 'Ormoc General Blood Bank, Ormoc City, Leyte',
    },
];

const researcherProfiles: readonly Researcher[] = [
    {
        name: 'Morallos, Clyde Emmanuel',
        role: 'Project Lead, Developer',
        affiliation: 'Aima Ormoc Capstone Initiative',
    },
    {
        name: 'Tupaz, Wendel',
        role: 'Developer',
        affiliation: 'Aima Ormoc Capstone Initiative',
    },
    {
        name: 'Casera, Bernard Glenn',
        role: 'Developer',
        affiliation: 'Aima Ormoc Capstone Initiative',
    },
];

const communityImages: readonly CommunityImageSlot[] = [
    {
        url: '/images/landing/community-donors.jpg',
        alt: 'Donors and healthcare partners shaking hands in community setting',
        title: 'Community Partnerships',
        caption: 'Connecting willing donors with local blood facilities across Ormoc.',
    },
    {
        url: '/images/landing/ormoc-hero.jpg',
        alt: 'Ormoc City coastline and landscape',
        title: 'Ormoc City Lifeline',
        caption: 'Civic blood donation coordination serving all barangays.',
    },
    {
        url: '/images/landing/hospital-room.png',
        alt: 'Hospital blood collection suite with clinical staff attending donors',
        title: 'Clinical Facility Donation Suites',
        caption: 'Comfortable, sanitized donation beds with certified phlebotomists.',
    },
    {
        url: '/images/landing/hospital-ward.png',
        alt: 'Hospital ward post-donation recovery lounge',
        title: 'Post-Donation Recovery Lounge',
        caption: 'Dedicated resting areas equipped with hydration and refreshment stations.',
    },
];

// The FAQ is the donor help content shared with the donor panel and the donor app (resources/content/donor-help.json).
const faqs: readonly FaqItem[] = helpFaqs as readonly FaqItem[];

function isDriveHappeningNow(drive: BloodDrive, now: Date = NOW): boolean {
    const start = new Date(drive.start_time);
    const end = new Date(drive.end_time);
    return start <= now && now <= end;
}

function upcomingDrives(drives: readonly BloodDrive[] = bloodDrives, now: Date = NOW): readonly BloodDrive[] {
    return drives.filter((d) => new Date(d.end_time) >= now).sort((a, b) => new Date(a.start_time).getTime() - new Date(b.start_time).getTime());
}

export { bloodDrives, communityImages, facilities, faqs, isDriveHappeningNow, researcherProfiles, upcomingDrives };
