import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { followBrowserLink } from '@/lib/browser-links';
import { Link } from '@inertiajs/react';
import { Copy, Hash, Link2, type LucideIcon, Share2 } from 'lucide-react';
import { useId } from 'react';
import { toast } from 'sonner';

const shareDetails = {
    request: {
        title: 'Share this request',
        description: 'Anyone with this link can view aggregate progress without an account.',
        linkLabel: 'Public progress link',
        referenceLabel: 'Request reference',
    },
    drive: {
        title: 'Share this drive',
        description: 'Anyone with this link can view the blood drive schedule and venue without an account.',
        linkLabel: 'Public drive link',
        referenceLabel: 'Drive reference',
    },
};

interface Props {
    kind: keyof typeof shareDetails;
    publicUrl: string;
    facebookUrl: string;
    reference: string;
}

interface CopyableFieldProps {
    label: string;
    value: string;
    icon: LucideIcon;
    copyLabel: string;
    copiedMessage: string;
}

function CopyableField({ label, value, icon: Icon, copyLabel, copiedMessage }: CopyableFieldProps) {
    const id = useId();

    async function copyValue() {
        try {
            await navigator.clipboard.writeText(value);
            toast.success(copiedMessage);
        } catch {
            toast.error('Could not copy', { description: 'Select the link or reference to copy it manually.' });
        }
    }

    return (
        <Field>
            <FieldLabel htmlFor={id}>{label}</FieldLabel>
            <InputGroup>
                <InputGroupAddon>
                    <Icon aria-hidden="true" />
                </InputGroupAddon>
                <InputGroupInput id={id} value={value} readOnly onFocus={(event) => event.currentTarget.select()} />
                <InputGroupAddon align="inline-end">
                    <InputGroupButton size="icon-sm" aria-label={copyLabel} onClick={copyValue}>
                        <Copy aria-hidden="true" />
                    </InputGroupButton>
                </InputGroupAddon>
            </InputGroup>
        </Field>
    );
}

export default function ShareLinkDialog({ kind, publicUrl, facebookUrl, reference }: Props) {
    const { title, description, linkLabel, referenceLabel } = shareDetails[kind];

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button type="button" variant="outline">
                    <Share2 aria-hidden="true" data-icon="inline-start" /> Share
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <DialogHeader className="pr-8">
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <FieldGroup className="gap-5">
                    <CopyableField label={linkLabel} value={publicUrl} icon={Link2} copyLabel="Copy link" copiedMessage="Link copied" />
                    <CopyableField label={referenceLabel} value={reference} icon={Hash} copyLabel="Copy reference" copiedMessage="Reference copied" />
                </FieldGroup>
                <DialogFooter showCloseButton>
                    <Button asChild>
                        <Link onClick={followBrowserLink} href={facebookUrl} target="_blank" rel="noopener noreferrer">
                            <Share2 aria-hidden="true" data-icon="inline-start" /> Share to Facebook{' '}
                            <span className="sr-only">(opens in a new tab)</span>
                        </Link>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
