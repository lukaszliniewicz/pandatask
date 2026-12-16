import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Tabs, Disclosure, DateNavigator, Combobox } from '../../src/components/ui';
import '../../assets/scss/main.scss';

const PEOPLE = [
    { value: 'ada', label: 'Ada Example' },
    { value: 'alex', label: 'Alex Morgan', secondary: 'Trustee' },
    { value: 'ben', label: 'Ben Example' },
    { value: 'sam', label: 'Sam Okafor' },
];

const FRUITS = ['Apple', 'Apricot', 'Banana', 'Cherry', 'Grape', 'Pear']
    .map((name) => ({ value: name.toLowerCase(), label: name }));

const Fixture = () => {
    const [monthLabel, setMonthLabel] = useState('December 2026');
    const [rangeLabel, setRangeLabel] = useState('8 Dec 2026 – 14 Dec 2026');
    const [singleValue, setSingleValue] = useState('');
    const [singleSelected, setSingleSelected] = useState('');
    const [multiSelected, setMultiSelected] = useState([PEOPLE[0]]);
    const [asyncValue, setAsyncValue] = useState('');
    const [asyncResult, setAsyncResult] = useState('');

    return (
        <main className="pandat69-root" style={{ maxWidth: 720, margin: '0 auto' }}>
            <h1>Navigation components</h1>

            <h2>Tabs, four</h2>
            <Tabs
                ariaLabel="Fixture sections"
                defaultValue="one"
                items={[
                    { id: 'one', label: 'First', panel: <p>First panel content.</p> },
                    { id: 'two', label: 'Second', panel: <p>Second panel content.</p> },
                    { id: 'three', label: 'Third', panel: <p>Third panel content.</p> },
                    { id: 'four', label: 'Fourth', panel: <p>Fourth panel content.</p> },
                ]}
            />

            <h2>Tabs, eight in a narrow strip</h2>
            <div style={{ width: 300 }}>
                <Tabs
                    ariaLabel="Scrolling sections"
                    defaultValue="alpha"
                    items={['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel'].map((label) => ({
                        id: label.toLowerCase(),
                        label,
                        panel: <p>{label} panel content.</p>,
                    }))}
                />
            </div>

            <h2>Tabs, with a disabled tab</h2>
            <Tabs
                ariaLabel="Sections with a disabled tab"
                defaultValue="open"
                items={[
                    { id: 'open', label: 'Open', panel: <p>Open panel content.</p> },
                    { id: 'closed', label: 'Closed', disabled: true, panel: <p>Closed panel content.</p> },
                    { id: 'after', label: 'After', panel: <p>After panel content.</p> },
                ]}
            />

            <h2>Disclosure</h2>
            <Disclosure title="Open section" defaultOpen>
                <p>Open section content.</p>
            </Disclosure>
            <Disclosure title="Closed section" hint="A short hint">
                <p>Closed section content.</p>
            </Disclosure>
            <Disclosure title="Outer section" defaultOpen>
                <p>Outer content.</p>
                <Disclosure variant="inline" headingLevel={4} title="Inner section">
                    <p>Inner section content.</p>
                </Disclosure>
            </Disclosure>

            <h2>Date navigator</h2>
            <DateNavigator
                label={monthLabel}
                compactLabel="Dec 2026"
                previousAriaLabel="Previous month"
                nextAriaLabel="Next month"
                onPrevious={() => setMonthLabel('November 2026')}
                onNext={() => setMonthLabel('January 2027')}
                onToday={() => setMonthLabel('December 2026')}
                onJump={() => setMonthLabel('Chosen month')}
            />
            <DateNavigator
                compact
                label={rangeLabel}
                compactLabel="8 – 14 Dec"
                previousAriaLabel="Previous week"
                nextAriaLabel="Next week"
                onPrevious={() => setRangeLabel('1 Dec 2026 – 7 Dec 2026')}
                onNext={() => setRangeLabel('15 Dec 2026 – 21 Dec 2026')}
                onToday={() => setRangeLabel('8 Dec 2026 – 14 Dec 2026')}
                onJump={() => setRangeLabel('Chosen week')}
            />
            <DateNavigator
                label="8 December 2026 to 14 December 2026 in a long range label"
                compactLabel="8 – 14 Dec"
                onPrevious={() => {}}
                onNext={() => {}}
                onToday={() => {}}
                onJump={() => {}}
            />

            <h2>Comboboxes</h2>
            <p>
                <Combobox id="combo-closed" label="Person, closed" placeholder="Search people" options={PEOPLE} />
            </p>
            <div style={{ height: 210 }}>
                <Combobox
                    id="combo-open"
                    label="Person, open with results"
                    placeholder="Search people"
                    options={PEOPLE}
                    open
                />
            </div>
            <div style={{ height: 120 }}>
                <Combobox
                    id="combo-loading"
                    label="Person, loading"
                    placeholder="Search people"
                    options={[]}
                    loading
                    open
                    defaultValue="Lu"
                />
            </div>
            <div style={{ height: 120 }}>
                <Combobox
                    id="combo-empty"
                    label="Person, no results"
                    placeholder="Search people"
                    options={[]}
                    open
                    defaultValue="Zzz"
                />
            </div>
            <p>
                <Combobox
                    id="combo-selected"
                    label="Person, with a selection"
                    placeholder="Search people"
                    options={PEOPLE}
                    value={singleValue}
                    onChange={setSingleValue}
                    onSelect={(option) => setSingleSelected(option.label)}
                />
            </p>
            <p role="status">Selected person: {singleSelected || 'none'}</p>
            <p>
                <Combobox
                    id="combo-multiple"
                    label="People, multiple selection"
                    placeholder="Add people"
                    options={PEOPLE}
                    multiple
                    selected={multiSelected}
                    onSelect={(option) => setMultiSelected((current) => (
                        current.some((item) => item.value === option.value) ? current : [...current, option]
                    ))}
                    onRemove={(option) => setMultiSelected((current) => current.filter((item) => item.value !== option.value))}
                />
            </p>
            <p>
                <Combobox
                    id="combo-async"
                    label="Fruit, search as you type"
                    placeholder="Search fruit"
                    value={asyncValue}
                    onChange={setAsyncValue}
                    loadOptions={(query) => new Promise((resolve) => {
                        setTimeout(() => resolve(FRUITS.filter((fruit) => fruit.label.toLowerCase().includes(query.toLowerCase()))), 120);
                    })}
                    onSelect={(option) => setAsyncResult(option.label)}
                />
            </p>
            <p role="status">Selected fruit: {asyncResult || 'none'}</p>
            <p>
                <Combobox id="combo-disabled" label="Person, disabled" placeholder="Search people" options={PEOPLE} disabled />
            </p>
            <p>
                <Combobox
                    id="combo-error"
                    label="Person, error"
                    placeholder="Search people"
                    options={PEOPLE}
                    error="People could not be loaded. Try again."
                />
            </p>
            <div style={{ width: 280 }}>
                <Combobox id="combo-narrow" label="Person, narrow" placeholder="Search people" options={PEOPLE} />
            </div>
        </main>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
