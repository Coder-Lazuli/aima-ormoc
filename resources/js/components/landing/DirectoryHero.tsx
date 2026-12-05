import { SHELL_WIDTH } from './Section';

export default function DirectoryHero({ title, description, image }: { title: string; description: string; image: string }) {
    return (
        <section className="bg-background relative isolate overflow-hidden border-b">
            <img src={image} alt="" width={1600} height={600} className="absolute inset-0 -z-20 h-full w-full object-cover object-right" />
            <div
                aria-hidden="true"
                className="from-background via-background/95 to-background/60 md:via-background/90 md:to-background/10 absolute inset-0 -z-10 bg-linear-to-r via-70% md:via-45%"
            />
            <div aria-hidden="true" className="bg-primary/5 absolute inset-0 -z-10" />
            <div className={`${SHELL_WIDTH} flex min-h-80 items-center py-14 sm:min-h-88 sm:py-16`}>
                <div className="max-w-2xl">
                    <h1 className="text-foreground font-heading text-4xl leading-tight font-medium tracking-tight text-balance sm:text-5xl">
                        {title}
                    </h1>
                    <p className="text-foreground/70 mt-5 max-w-xl text-base leading-relaxed">{description}</p>
                </div>
            </div>
        </section>
    );
}
