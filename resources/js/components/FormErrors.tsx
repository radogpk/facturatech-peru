interface FormErrorsProps {
    errors: Record<string, string | undefined>;
}

export function FormErrors({ errors }: FormErrorsProps) {
    const entries = Object.entries(errors).filter((entry): entry is [string, string] => Boolean(entry[1]));
    if (entries.length === 0) {
        return null;
    }

    return (
        <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800">
            <div className="font-semibold">Revisa los siguientes errores:</div>
            <ul className="mt-1 list-disc pl-4">
                {entries.map(([key, msg]) => (
                    <li key={key}>{msg}</li>
                ))}
            </ul>
        </div>
    );
}
