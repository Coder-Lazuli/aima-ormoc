/** Throwaway: section-order-only preview at /?prototype=narrative. */
import BloodDrives, { type PublicBloodDrive } from './BloodDrives';
import BloodNeeds from './BloodNeeds';
import CommunityStory from './CommunityStory';
import DonationGuide from './DonationGuide';
import Facilities, { type PublicFacility } from './Facilities';
import Hero from './Hero';
import MobileAppBanner from './MobileAppBanner';

interface Props {
    drives: PublicBloodDrive[];
    facilities: PublicFacility[];
}

export default function NarrativePrototype({ drives, facilities }: Props) {
    return (
        <>
            <Hero />
            <BloodNeeds />
            <CommunityStory />
            <Facilities facilities={facilities} />
            <BloodDrives drives={drives} />
            <DonationGuide />
            <MobileAppBanner />
        </>
    );
}
