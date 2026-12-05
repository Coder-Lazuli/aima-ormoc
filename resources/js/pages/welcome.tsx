import { Head } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

import BloodDrives, { type PublicBloodDrive } from '@/components/landing/BloodDrives';
import BloodNeeds from '@/components/landing/BloodNeeds';
import CommunityStory from '@/components/landing/CommunityStory';
import DonationGuide from '@/components/landing/DonationGuide';
import Facilities, { type PublicFacility } from '@/components/landing/Facilities';
import Hero from '@/components/landing/Hero';
import MobileAppBanner from '@/components/landing/MobileAppBanner';
import OpenRequests, { type PublicBloodRequest } from '@/components/landing/OpenRequests';
import { SiteShell } from '@/components/landing/PublicLayout';
import { animateWelcome } from '@/lib/welcome-motion';

interface Props {
    drives: PublicBloodDrive[];
    facilities: PublicFacility[];
    openRequests: PublicBloodRequest[];
}

export default function Welcome({ drives, facilities, openRequests }: Props) {
    const content = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (content.current) {
            return animateWelcome(content.current);
        }
    }, []);

    return (
        <>
            <Head title="AIMA ORMOC — Be the donor Ormoc is looking for">
                <meta
                    name="description"
                    content="AIMA Ormoc connects willing donors with the blood banks and stations that keep our community steady. Find a facility, attend a blood drive, and learn how to donate."
                />
                <meta property="og:title" content="AIMA ORMOC · Be the donor Ormoc is looking for" />
                <meta
                    property="og:description"
                    content="Find a blood bank or donation drive in Ormoc, prepare for your visit, and help maintain the blood supply local hospital teams rely on."
                />
            </Head>

            <SiteShell>
                <div ref={content}>
                    <Hero />

                    <BloodNeeds />

                    <OpenRequests requests={openRequests} />

                    <CommunityStory />

                    <Facilities facilities={facilities} />

                    <BloodDrives drives={drives} />

                    <DonationGuide />

                    <MobileAppBanner />
                </div>
            </SiteShell>
        </>
    );
}
