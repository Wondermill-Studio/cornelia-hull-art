import { ArrowRight, Heart } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const variants = [
    'default',
    'secondary',
    'outline',
    'ghost',
    'link',
    'destructive',
] as const;

const sizes = ['sm', 'default', 'lg'] as const;

export function Buttons() {
    return (
        <div className="flex flex-col gap-6">
            {/* Scrolls sideways on phones; focusable so keyboards can too. */}
            <div
                role="region"
                aria-label="Button variants and sizes"
                tabIndex={0}
                className="overflow-x-auto"
            >
                <table className="text-small">
                    <thead>
                        <tr className="text-left text-muted-foreground">
                            <th className="pr-6 pb-3 font-semibold">Variant</th>
                            {sizes.map((size) => (
                                <th
                                    key={size}
                                    className="pr-6 pb-3 font-semibold"
                                >
                                    {size}
                                </th>
                            ))}
                            <th className="pr-6 pb-3 font-semibold">icon</th>
                            <th className="pb-3 font-semibold">disabled</th>
                        </tr>
                    </thead>
                    <tbody>
                        {variants.map((variant) => (
                            <tr key={variant}>
                                <th
                                    scope="row"
                                    className="py-2 pr-6 text-left font-semibold"
                                >
                                    {variant}
                                </th>
                                {sizes.map((size) => (
                                    <td key={size} className="py-2 pr-6">
                                        <Button variant={variant} size={size}>
                                            Enter the gallery
                                        </Button>
                                    </td>
                                ))}
                                <td className="py-2 pr-6">
                                    <Button
                                        variant={variant}
                                        size="icon"
                                        aria-label="Add to favourites"
                                    >
                                        <Heart />
                                    </Button>
                                </td>
                                <td className="py-2">
                                    <Button variant={variant} disabled>
                                        Unavailable
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <div className="flex flex-wrap items-center gap-4">
                <Button asChild>
                    <a href="#buttons">
                        As a link <ArrowRight />
                    </a>
                </Button>
                <Button
                    variant="outline"
                    size="lg"
                    className="text-small tracking-caps uppercase"
                >
                    Ask about this piece
                </Button>
            </div>
        </div>
    );
}

export function FormControls() {
    return (
        <form
            className="grid max-w-xl gap-6"
            onSubmit={(event) => event.preventDefault()}
        >
            <div className="grid gap-2">
                <Label htmlFor="styleguide-name">Your name</Label>
                <Input id="styleguide-name" placeholder="Cornelia" />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="styleguide-email">Email</Label>
                <Input
                    id="styleguide-email"
                    type="email"
                    defaultValue="not-an-email"
                    aria-invalid
                    aria-describedby="styleguide-email-error"
                />
                <p
                    id="styleguide-email-error"
                    className="text-small text-destructive-foreground"
                >
                    Please enter a valid email address.
                </p>
            </div>
            <div className="grid gap-2">
                <Label htmlFor="styleguide-disabled">Disabled</Label>
                <Input
                    id="styleguide-disabled"
                    disabled
                    defaultValue="Not editable"
                />
            </div>
        </form>
    );
}

export function Badges() {
    return (
        <div className="flex flex-wrap items-center gap-3">
            <Badge>Painted stone</Badge>
            <Badge variant="secondary">2 faces</Badge>
            <Badge variant="outline">Framed painting</Badge>
            <Badge variant="destructive">Sold</Badge>
        </div>
    );
}

export function CardSample() {
    return (
        <Card className="max-w-md rounded-panel">
            <CardHeader>
                {/* A real heading takes the theme's heading font and weight. */}
                <h3 className="text-h3">Turn it over</h3>
                <CardDescription>From the worktable</CardDescription>
            </CardHeader>
            <CardContent className="text-body text-muted-foreground">
                An eagle in flight on one face, a bighorn on the rocks of
                another. Many of the stones hold more than one scene.
            </CardContent>
            <CardFooter className="gap-3">
                <Button>See the stone</Button>
                <Button variant="ghost">Later</Button>
            </CardFooter>
        </Card>
    );
}
