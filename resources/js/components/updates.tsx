/** Neue Rechte und Zuordnungen, die ein Modul mitbringt. */
export function Updates({ groups }: { groups: { title: string; items: string[] }[] }) {
    return (
        <div className="flex flex-col gap-3 text-sm">
            {groups.map((group) => (
                <div key={group.title}>
                    <h3 className="font-medium">{group.title}</h3>
                    <ul className="list-disc pl-5 text-muted-foreground">
                        {group.items.map((item) => (
                            <li key={item}>{item}</li>
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}
