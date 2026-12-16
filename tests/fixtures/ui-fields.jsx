import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    Field,
    TextInput,
    Textarea,
    Select,
    SearchInput,
    DateField,
    FileInput,
} from '../../src/components/ui';
import '../../assets/scss/main.scss';

const longText = [
    'First line of a long note that keeps going.',
    'Second line with more detail about the gathering.',
    'Third line explaining the arrangements.',
    'Fourth line.',
    'Fifth line.',
    'Sixth line.',
    'Seventh line.',
    'Eighth line.',
    'Ninth line.',
    'Tenth line.',
    'Eleventh line.',
    'Twelfth line.',
].join('\n');

const Fixture = () => {
    const [search, setSearch] = useState('gathering');
    const [startDate, setStartDate] = useState('2026-12-12');
    const [notes, setNotes] = useState(longText);

    return (
        <main
            className="pandat69-container"
            style={{ padding: 24 }}
        >
            <h1>Field components</h1>

            <Field label="Task name" hint="Use a short, clear name.">
                <TextInput placeholder="For example, Prepare the newsletter" onChange={() => {}} />
            </Field>

            <Field label="Project name">
                <TextInput value="Gathering programme" onChange={() => {}} />
            </Field>

            <Field label="Reference" marker="required">
                <TextInput value="REF-204" onChange={() => {}} />
            </Field>

            <Field label="Nickname" marker="optional">
                <TextInput onChange={() => {}} />
            </Field>

            <Field label="Archived title">
                <TextInput value="Old title" disabled onChange={() => {}} />
            </Field>

            <Field label="Saved title">
                <TextInput value="Saved title" readOnly onChange={() => {}} />
            </Field>

            <Field
                label="Title with error"
                hint="Hint for the title field."
                error="Enter a title."
            >
                <TextInput value="" onChange={() => {}} />
            </Field>

            <Field label="A very long label for a field that explains exactly what is being asked here">
                <TextInput
                    value="A long value that keeps going and going so we can see how the field wraps its text at narrow widths without overflowing its container"
                    onChange={() => {}}
                />
            </Field>

            <Field label="Small field">
                <TextInput size="sm" value="Compact" onChange={() => {}} />
            </Field>

            <Field label="Priority">
                <TextInput type="number" min="1" max="10" value="7" onChange={() => {}} />
            </Field>

            <Field label="Short notes">
                <Textarea rows={2} value="One line" onChange={() => {}} />
            </Field>

            <Field label="Long notes">
                <Textarea rows={3} value={notes} onChange={(event) => setNotes(event.target.value)} />
            </Field>

            <Field label="Stage">
                <Select defaultValue="preparation">
                    <option value="idea">Idea</option>
                    <option value="preparation">
                        Preparation, including booking the hall, inviting speakers and confirming the programme
                    </option>
                    <option value="done">Done</option>
                </Select>
            </Field>

            <Field label="Stage with error" error="Choose a stage.">
                <Select defaultValue="" invalid>
                    <option value="">Choose a stage</option>
                    <option value="idea">Idea</option>
                </Select>
            </Field>

            <Field label="Stage disabled">
                <Select defaultValue="idea" disabled>
                    <option value="idea">Idea</option>
                    <option value="done">Done</option>
                </Select>
            </Field>

            <div>
                <SearchInput
                    aria-label="Search tasks"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Search tasks"
                />
            </div>
            <div>
                <SearchInput aria-label="Search notes" placeholder="Search notes" onChange={() => {}} />
            </div>

            <Field label="Start date">
                <DateField value={startDate} onChange={(event) => setStartDate(event.target.value)} />
            </Field>

            <Field label="End date">
                <DateField value="" onChange={() => {}} />
            </Field>

            <Field label="Locked date">
                <DateField value="2026-12-12" disabled onChange={() => {}} />
            </Field>

            <Field label="Attachment" hint="Choose a PDF or image.">
                <FileInput />
            </Field>

            <Field label="Picture">
                <FileInput buttonLabel="Add an image" fileName="gathering-photo.jpg" />
            </Field>
        </main>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
