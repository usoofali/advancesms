import pdfMake from 'pdfmake/build/pdfmake';
import pdfFonts from 'pdfmake/build/vfs_fonts';
import timesFont from 'pdfmake/build/standard-fonts/Times';
import helveticaFont from 'pdfmake/build/standard-fonts/Helvetica';

// Configure vfs and standard rich fonts safely for Vite/ESM
const vfs = (pdfFonts as any)?.pdfMake?.vfs || (pdfFonts as any)?.default?.pdfMake?.vfs || pdfFonts;
if (vfs) {
    (pdfMake as any).vfs = vfs;
}

if ((pdfMake as any).addFontContainer) {
    try {
        const resolvedTimes = (timesFont as any)?.default || timesFont;
        const resolvedHelvetica = (helveticaFont as any)?.default || helveticaFont;
        if (resolvedTimes) (pdfMake as any).addFontContainer(resolvedTimes);
        if (resolvedHelvetica) (pdfMake as any).addFontContainer(resolvedHelvetica);
    } catch {
        // Fallback to built-in Roboto if standard font container registration fails
    }
}

export interface StudentMarkItem {
    id: number;
    subject_name: string;
    subject_code: string;
    ca1: number | null;
    ca2: number | null;
    ca3: number | null;
    exam_score: number | null;
    total_score: number;
    grade: string;
    grade_point?: number;
    remark: string;
    teacher_comment?: string | null;
    is_absent?: boolean;
}

export function isMarkAbsent(mark: StudentMarkItem): boolean {
    if (mark.is_absent !== undefined) {
        return Boolean(mark.is_absent);
    }
    const isZeroOrNull = (val: number | string | null | undefined) =>
        val === null || val === undefined || val === '' || Number(val) === 0;

    return (
        isZeroOrNull(mark.ca1) &&
        isZeroOrNull(mark.ca2) &&
        isZeroOrNull(mark.ca3) &&
        isZeroOrNull(mark.exam_score) &&
        isZeroOrNull(mark.total_score)
    );
}

export interface StudentReportItem {
    id: number;
    admission_number: string;
    student_name: string;
    gender: string;
    roll_number: string | null;
    date_of_birth?: string | null;
    state_of_origin?: string | null;
    guardian_name?: string | null;
    guardian_phone?: string | null;
    marks: StudentMarkItem[];
    total_score: number;
    average_score: number;
    subjects_count: number;
    class_position: string;
    section_position?: string;
    attendance: {
        days_present: number;
        days_late: number;
        days_absent: number;
        days_excused?: number;
        total_days: number;
        rate: number;
    };
    remarks: {
        teacher: string;
        principal: string;
    };
}

export interface NextTermInfo {
    id?: number;
    name: string;
    session_name?: string;
    start_date: string;
    school_fee?: string | number | null;
}

export interface BatchReportCardData {
    session_name: string;
    term_name: string;
    class_school_fee?: string | number | null;
    default_next_term?: NextTermInfo | null;
    class_name: string;
    section_name: string;
    class_total_students: number;
    section_total_students?: number;
    highest_class_average: number;
    lowest_class_average: number;
    class_total_average: number;
    school: {
        name: string;
        code: string;
        motto: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
        principal_name: string | null;
        logo_url: string | null;
        logo_base64?: string | null;
        stamp_url: string | null;
        stamp_base64?: string | null;
        letterhead_base64: string | null;
        letterhead_top_margin: number;
        letterhead_bottom_margin: number;
        letterhead_left_margin: number;
        letterhead_right_margin: number;
        currency_symbol?: string;
        show_report_card_attendance?: boolean;
    };
    exam: {
        id: number;
        name: string;
        ca_count: number;
        max_ca1: number;
        max_ca2: number;
        max_ca3: number;
        max_exam: number;
        ca1_label: string;
        ca2_label: string;
        ca3_label: string;
    };
    students: StudentReportItem[];
    grades: Array<{
        name: string;
        grade_point: string | number;
        mark_from: string | number;
        mark_to: string | number;
        remark: string;
    }>;
}

export interface BatchPdfProgress {
    stage: 'compiling' | 'rendering' | 'complete';
    current: number;
    total: number;
    percentage: number;
    message: string;
}

export interface BatchPdfOptions {
    useLetterheadImage: boolean;
    style: 'minimal' | 'comprehensive';
    includeAttendance?: boolean;
    nextTerm?: NextTermInfo | null;
    fontPairing?: 'academic_serif' | 'modern_sans' | 'classic_formal';
    topMargin?: number;
    bottomMargin?: number;
    leftMargin?: number;
    rightMargin?: number;
    onProgress?: (progress: BatchPdfProgress) => void;
}

function formatPdfDate(dateStr: string | null | undefined): string {
    if (!dateStr) {
        return 'TBA';
    }

    const parsed = new Date(`${dateStr.substring(0, 10)}T00:00:00`);
    if (Number.isNaN(parsed.getTime())) {
        return dateStr;
    }

    return parsed.toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
}

function formatPdfCurrency(
    amount: string | number | null | undefined,
    currencySymbol?: string,
): string | null {
    if (amount === null || amount === undefined || amount === '') {
        return null;
    }

    const numericAmount = Number(amount);
    if (Number.isNaN(numericAmount)) {
        return null;
    }

    // Standard Type1 PDF fonts (Helvetica, Times) use WinAnsi encoding and cannot render '₦' (U+20A6)
    const rawSymbol = currencySymbol || '₦';
    const safePrefix = rawSymbol === '₦' ? 'NGN ' : rawSymbol;

    return `${safePrefix}${numericAmount.toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
}

/**
 * Generate and download a consolidated, multi-page batch report card PDF for a class.
 */
export async function generateClassBatchReportPdf(
    data: BatchReportCardData,
    options: BatchPdfOptions
): Promise<void> {
    if (!data.students || data.students.length === 0) {
        throw new Error('No students found to generate report cards for.');
    }

    const topMargin = options.topMargin ?? (data.school.letterhead_top_margin || 120);
    const bottomMargin = options.bottomMargin ?? (data.school.letterhead_bottom_margin || 50);
    const leftMargin = options.leftMargin ?? (data.school.letterhead_left_margin || 40);
    const rightMargin = options.rightMargin ?? (data.school.letterhead_right_margin || 40);

    const caCount = Number(data.exam?.ca_count || 3);
    const ca1Label = data.exam?.ca1_label || 'CA 1';
    const ca2Label = data.exam?.ca2_label || 'CA 2';
    const ca3Label = data.exam?.ca3_label || 'CA 3';

    // Rich Typography & Font Styling Configuration
    const fontPairing = options.fontPairing || 'academic_serif';
    const titleFont = fontPairing === 'modern_sans' ? 'Helvetica' : 'Times';
    const bodyFont = fontPairing === 'classic_formal' ? 'Times' : 'Helvetica';
    const studentNameFont = fontPairing === 'modern_sans' ? 'Helvetica' : 'Times';
    const remarksFont = fontPairing === 'modern_sans' ? 'Helvetica' : 'Times';

    const pdfContent: any[] = [];
    const totalStudentsInClass = data.class_total_students || data.students.length;
    const totalStudentsInSection = data.section_total_students || totalStudentsInClass;
    const totalStudents = data.students.length;
    const includeAttendance = options.includeAttendance ?? (data.school.show_report_card_attendance ?? true);
    const resolvedNextTerm = options.nextTerm !== undefined ? options.nextTerm : (data.default_next_term ?? null);
    const nextTermDateLabel = resolvedNextTerm ? formatPdfDate(resolvedNextTerm.start_date) : null;
    const nextTermFeeLabel = resolvedNextTerm
        ? formatPdfCurrency(resolvedNextTerm.school_fee ?? data.class_school_fee, data.school.currency_symbol)
        : null;

    options.onProgress?.({
        stage: 'compiling',
        current: 0,
        total: totalStudents,
        percentage: 0,
        message: `Preparing student records (0 / ${totalStudents})...`,
    });
    await new Promise((resolve) => setTimeout(resolve, 10));

    for (let index = 0; index < totalStudents; index++) {
        const student = data.students[index];
        const isLastStudent = index === totalStudents - 1;
        const overallAverage = student.average_score.toFixed(1);

        if (options.style === 'comprehensive') {
            // =========================================================================
            // COMPREHENSIVE STYLE (Full Bio-Data, Side-by-Side Standings, Signatures)
            // =========================================================================

            // 1. Institutional Header (If not using pre-printed letterhead)
            if (!options.useLetterheadImage || !data.school.letterhead_base64) {
                const headerCols: any[] = [];

                if (data.school.logo_base64) {
                    headerCols.push({
                        image: data.school.logo_base64,
                        fit: [44, 44],
                        width: 52,
                    });
                }

                headerCols.push({
                    stack: [
                        { text: data.school.name.toUpperCase(), font: titleFont, fontSize: 14, bold: true, color: '#0f172a', characterSpacing: 0.5 },
                        data.school.motto ? { text: `"${data.school.motto}"`, font: titleFont, fontSize: 8, italics: true, color: '#475569', margin: [0, 1, 0, 1] } : {},
                        {
                            text: [
                                data.school.address ? `${data.school.address} ` : '',
                                data.school.phone ? `• Tel: ${data.school.phone} ` : '',
                                data.school.email ? `• ${data.school.email}` : '',
                            ],
                            fontSize: 8,
                            color: '#64748b',
                        },
                    ],
                    width: '*',
                });

                headerCols.push({
                    stack: [
                        { text: 'ACADEMIC YEAR', fontSize: 7.5, bold: true, color: '#64748b', alignment: 'right' },
                        { text: data.session_name, fontSize: 11, bold: true, color: '#0f172a', alignment: 'right' },
                        { text: data.term_name, fontSize: 9.5, bold: true, color: '#334155', alignment: 'right', margin: [0, 2, 0, 0] },
                    ],
                    width: 115,
                });

                pdfContent.push({
                    columns: headerCols,
                    margin: [0, 0, 0, 6],
                });
            }

            // 2. Official Title Banner (Report Title = 14pt, clean with no background fill or border)
            pdfContent.push({
                text: 'OFFICIAL TERMINAL EXAMINATION REPORT CARD',
                font: titleFont,
                fontSize: 14,
                bold: true,
                alignment: 'center',
                color: '#0f172a',
                characterSpacing: titleFont === 'Times' ? 0.75 : 0.5,
                margin: [0, 0, 0, 20],
            });

            // 3. Student Bio-Data Matrix (Student & Exam Headers = 11pt, clean transparent background)
            pdfContent.push({
                table: {
                    widths: ['*', '*', '*', '*'],
                    body: [
                        [
                            {
                                stack: [
                                    { text: 'STUDENT FULL NAME', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: student.student_name.toUpperCase(), font: studentNameFont, fontSize: 11, bold: true, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'ADMISSION NUMBER', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: student.admission_number.toUpperCase(), fontSize: 11, bold: true, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'CLASS & SECTION', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: `${data.class_name} (${data.section_name})`, fontSize: 11, bold: true, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'GENDER', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: (student.gender || '—').toUpperCase(), fontSize: 11, bold: true, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                        ],
                        [
                            {
                                stack: [
                                    { text: 'DATE OF BIRTH', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: student.date_of_birth || 'Not Recorded', fontSize: 9.5, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'STATE OF ORIGIN', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: student.state_of_origin || 'N/A', fontSize: 9.5, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'PARENT / GUARDIAN', fontSize: 7, bold: true, color: '#64748b' },
                                    {
                                        text: `${student.guardian_name || 'N/A'}${student.guardian_phone ? ` (${student.guardian_phone})` : ''}`,
                                        fontSize: 9.5,
                                        color: '#0f172a',
                                        margin: [0, 1, 0, 0],
                                    },
                                ],
                            },
                            {
                                stack: [
                                    { text: 'ACADEMIC PERIOD', fontSize: 7, bold: true, color: '#64748b' },
                                    { text: `${data.term_name} (${data.session_name})`, fontSize: 9.5, bold: true, color: '#0f172a', margin: [0, 1, 0, 0] },
                                ],
                            },
                        ],
                    ],
                },
                layout: {
                    hLineColor: () => '#cbd5e1',
                    vLineColor: () => '#cbd5e1',
                },
                margin: [0, 0, 0, 7],
            });

            // 4. Subject Marks Table (Subject Table = 10pt, clean with no heavy individual cell fills)
            const headerRow: any[] = [
                { text: '#', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'SUBJECT', style: 'tableHeader', fontSize: 9 },
            ];

            headerRow.push({ text: ca1Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            if (caCount >= 2) {
                headerRow.push({ text: ca2Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            }
            if (caCount >= 3) {
                headerRow.push({ text: ca3Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            }

            headerRow.push(
                { text: 'EXAM', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'TOTAL', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'GRADE', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: "TEACHER'S REMARK", style: 'tableHeader', fontSize: 9 }
            );

            const tableBody: any[] = [headerRow];

            student.marks.forEach((mark, subIndex) => {
                const isAbsent = isMarkAbsent(mark);
                const row: any[] = [
                    { text: (subIndex + 1).toString(), alignment: 'center', fontSize: 9 },
                    { text: mark.subject_name, fontSize: 9, bold: true },
                ];

                row.push({ text: isAbsent ? '—' : (mark.ca1 !== null && mark.ca1 !== undefined ? mark.ca1.toString() : '—'), alignment: 'center', fontSize: 9 });
                if (caCount >= 2) {
                    row.push({ text: isAbsent ? '—' : (mark.ca2 !== null && mark.ca2 !== undefined ? mark.ca2.toString() : '—'), alignment: 'center', fontSize: 9 });
                }
                if (caCount >= 3) {
                    row.push({ text: isAbsent ? '—' : (mark.ca3 !== null && mark.ca3 !== undefined ? mark.ca3.toString() : '—'), alignment: 'center', fontSize: 9 });
                }

                row.push(
                    { text: isAbsent ? '—' : (mark.exam_score !== null && mark.exam_score !== undefined ? mark.exam_score.toString() : '—'), alignment: 'center', fontSize: 9 },
                    { text: isAbsent ? 'ABS' : mark.total_score.toString(), alignment: 'center', fontSize: 9, bold: true },
                    { text: isAbsent ? 'ABS' : (mark.grade || '—'), alignment: 'center', fontSize: 9, bold: true },
                    { text: isAbsent ? 'Absent' : (mark.teacher_comment || mark.remark || '—'), fontSize: 9, italics: true }
                );

                tableBody.push(row);
            });

            const widths: (number | string)[] = [18, '*'];
            widths.push(36); // CA1
            if (caCount >= 2) widths.push(36); // CA2
            if (caCount >= 3) widths.push(36); // CA3
            widths.push(40); // Exam
            widths.push(42); // Total
            widths.push(36); // Grade
            widths.push(85); // Teacher Remark

            pdfContent.push({
                table: {
                    headerRows: 1,
                    widths,
                    body: tableBody,
                },
                layout: {
                    fillColor: (rowIndex: number) => {
                        if (rowIndex === 0) return '#f8fafc';
                        return rowIndex % 2 === 0 ? '#fafafa' : null;
                    },
                    hLineColor: () => '#cbd5e1',
                    vLineColor: () => '#e2e8f0',
                },
                margin: [0, 0, 0, 7],
            });

            // 5. Academic Standing & Optional Attendance Profile (Summary Metrics = 9pt)
            if (includeAttendance) {
                const academicStandingTable = {
                    table: {
                        widths: ['*', '*'],
                        body: [
                            [
                                {
                                    text: 'TERMINAL ACADEMIC STANDING',
                                    font: titleFont,
                                    fontSize: 9,
                                    bold: true,
                                    color: '#1e293b',
                                    fillColor: '#f1f5f9',
                                    colSpan: 2,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                            ],
                            [
                                {
                                    stack: [
                                        { text: 'TOTAL SCORE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.total_score} / ${student.marks.length * 100}`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'TERMINAL AVERAGE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${overallAverage}%`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                            ],
                            [
                                {
                                    stack: [
                                        { text: 'POSITION IN SECTION', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.section_position || student.class_position} of ${totalStudentsInSection}`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'POSITION IN CLASS', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.class_position} of ${totalStudentsInClass}`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                            ],
                            [
                                {
                                    text: `Class Avg: ${data.class_total_average}%  •  Highest: ${data.highest_class_average}%  •  Lowest: ${data.lowest_class_average}%`,
                                    fontSize: 7.5,
                                    color: '#475569',
                                    colSpan: 2,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                            ],
                        ],
                    },
                    layout: {
                        hLineColor: () => '#cbd5e1',
                        vLineColor: () => '#e2e8f0',
                    },
                };

                const attendanceTable = {
                    table: {
                        widths: ['*', '*'],
                        body: [
                            [
                                {
                                    text: 'ATTENDANCE & PUNCTUALITY PROFILE',
                                    font: titleFont,
                                    fontSize: 9,
                                    bold: true,
                                    color: '#1e293b',
                                    fillColor: '#f1f5f9',
                                    colSpan: 2,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                            ],
                            [
                                {
                                    stack: [
                                        { text: 'RECORDED SCHOOL DAYS', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.attendance.total_days} Days`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'ATTENDANCE RATE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.attendance.rate}%`, fontSize: 9, bold: true, color: '#0f172a' },
                                    ],
                                },
                            ],
                            [
                                {
                                    stack: [
                                        { text: 'DAYS PRESENT / LATE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.attendance.days_present} Present, ${student.attendance.days_late} Late`, fontSize: 8.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'DAYS ABSENT / EXCUSED', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.attendance.days_absent} Absent, ${student.attendance.days_excused || 0} Excused`, fontSize: 8.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                            ],
                            [
                                {
                                    text: 'Minimum Term Attendance Threshold: 85% Required',
                                    fontSize: 7.5,
                                    color: '#475569',
                                    colSpan: 2,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                            ],
                        ],
                    },
                    layout: {
                        hLineColor: () => '#cbd5e1',
                        vLineColor: () => '#e2e8f0',
                    },
                };

                pdfContent.push({
                    columns: [
                        { width: '*', ...academicStandingTable },
                        { width: 8, text: '' },
                        { width: '*', ...attendanceTable },
                    ],
                    margin: [0, 0, 0, 6],
                });
            } else {
                pdfContent.push({
                    table: {
                        widths: ['*', '*', '*', '*'],
                        body: [
                            [
                                {
                                    text: 'TERMINAL ACADEMIC STANDING',
                                    font: titleFont,
                                    fontSize: 9,
                                    bold: true,
                                    color: '#1e293b',
                                    fillColor: '#f1f5f9',
                                    colSpan: 4,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                                {},
                                {},
                            ],
                            [
                                {
                                    stack: [
                                        { text: 'TOTAL SCORE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.total_score} / ${student.marks.length * 100}`, fontSize: 9.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'TERMINAL AVERAGE', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${overallAverage}%`, fontSize: 9.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'POSITION IN SECTION', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.section_position || student.class_position} of ${totalStudentsInSection}`, fontSize: 9.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                                {
                                    stack: [
                                        { text: 'POSITION IN CLASS', fontSize: 7, color: '#64748b', bold: true },
                                        { text: `${student.class_position} of ${totalStudentsInClass}`, fontSize: 9.5, bold: true, color: '#0f172a' },
                                    ],
                                },
                            ],
                            [
                                {
                                    text: `Class Avg: ${data.class_total_average}%  •  Highest: ${data.highest_class_average}%  •  Lowest: ${data.lowest_class_average}%  •  Subjects Evaluated: ${student.subjects_count}`,
                                    fontSize: 7.5,
                                    color: '#475569',
                                    colSpan: 4,
                                    margin: [0, 2, 0, 2],
                                },
                                {},
                                {},
                                {},
                            ],
                        ],
                    },
                    layout: {
                        hLineColor: () => '#cbd5e1',
                        vLineColor: () => '#e2e8f0',
                    },
                    margin: [0, 0, 0, 6],
                });
            }

            // 6. Grading Scale Reference Benchmark Strip
            if (data.grades && data.grades.length > 0) {
                const gradeParts = data.grades.map(
                    (g) => `${g.name}: ${g.mark_from}-${g.mark_to}% (${g.remark})`
                );
                pdfContent.push({
                    table: {
                        widths: ['*'],
                        body: [
                            [
                                {
                                    text: [
                                        { text: 'Grading Benchmark: ', bold: true, color: '#334155' },
                                        { text: gradeParts.join('   •   '), color: '#475569' },
                                    ],
                                    fontSize: 7.5,
                                    margin: [0, 2, 0, 2],
                                },
                            ],
                        ],
                    },
                    layout: {
                        hLineColor: () => '#e2e8f0',
                        vLineColor: () => '#e2e8f0',
                    },
                    margin: [0, 0, 0, 6],
                });
            }

            // 6b. Next Term Resumption & School Fee Strip (Optional)
            if (resolvedNextTerm) {
                const nextTermCells: any[] = [
                    {
                        stack: [
                            { text: 'NEXT TERM', fontSize: 7, bold: true, color: '#64748b' },
                            {
                                text: resolvedNextTerm.session_name
                                    ? `${resolvedNextTerm.name} (${resolvedNextTerm.session_name})`
                                    : resolvedNextTerm.name,
                                fontSize: 8.5,
                                bold: true,
                                color: '#0f172a',
                                margin: [0, 1, 0, 0],
                            },
                        ],
                    },
                    {
                        stack: [
                            { text: 'NEXT TERM BEGINS', fontSize: 7, bold: true, color: '#64748b' },
                            {
                                text: nextTermDateLabel || 'TBA',
                                fontSize: 8.5,
                                bold: true,
                                color: '#0f172a',
                                margin: [0, 1, 0, 0],
                            },
                        ],
                    },
                    {
                        stack: [
                            { text: 'NEXT TERM SCHOOL FEE', fontSize: 7, bold: true, color: '#64748b', alignment: 'left' },
                            {
                                text: nextTermFeeLabel || '______________________',
                                fontSize: 8.5,
                                bold: Boolean(nextTermFeeLabel),
                                color: nextTermFeeLabel ? '#0f172a' : '#64748b',
                                alignment: 'left',
                                margin: [0, nextTermFeeLabel ? 1 : 3, 0, 0],
                            },
                        ],
                    },
                ];

                pdfContent.push({
                    table: {
                        widths: nextTermCells.map(() => '*'),
                        body: [nextTermCells],
                    },
                    layout: {
                        hLineColor: () => '#cbd5e1',
                        vLineColor: () => '#e2e8f0',
                    },
                    margin: [0, 0, 0, 6],
                });
            }

            // 7. Remarks & Endorsement Box (Remarks = 9pt, Principal Name & Title = 9pt)
            const principalSealStack: any[] = [];
            if (data.school.stamp_base64) {
                principalSealStack.push({
                    image: data.school.stamp_base64,
                    fit: [140, 52],
                    alignment: 'center',
                    margin: [0, 0, 0, 4],
                });
            } else {
                principalSealStack.push({
                    text: '[ Official Seal / Signature ]',
                    fontSize: 8,
                    italics: true,
                    color: '#94a3b8',
                    alignment: 'center',
                    margin: [0, 14, 0, 14],
                });
            }
            principalSealStack.push(
                { text: '_______________________________', fontSize: 8, alignment: 'center', color: '#64748b' },
                { text: (data.school.principal_name || 'The Principal').toUpperCase(), font: titleFont, fontSize: 9, bold: true, alignment: 'center', color: '#0f172a', margin: [0, 3, 0, 1] },
                { text: 'Principal / Head of School', fontSize: 9, color: '#475569', alignment: 'center' }
            );

            pdfContent.push({
                table: {
                    widths: ['*', 160],
                    body: [
                        [
                            {
                                stack: [
                                    {
                                        text: [
                                            { text: "FORM MASTER / CLASS TEACHER'S REMARK:\n", bold: true, fontSize: 8.5, color: '#334155' },
                                            { text: student.remarks.teacher || 'Satisfactory academic performance and character.', font: remarksFont, fontSize: 9, italics: true, color: '#0f172a' },
                                        ],
                                        margin: [0, 0, 0, 6],
                                    },
                                    {
                                        text: [
                                            { text: "PRINCIPAL'S OFFICIAL RECOMMENDATION:\n", bold: true, fontSize: 8.5, color: '#334155' },
                                            { text: student.remarks.principal || 'Promising results shown. Keep striving for academic excellence.', font: remarksFont, fontSize: 9, italics: true, color: '#0f172a' },
                                        ],
                                    },
                                ],
                                margin: [4, 4, 4, 4],
                            },
                            {
                                stack: principalSealStack,
                                margin: [2, 2, 2, 2],
                            },
                        ],
                    ],
                },
                layout: {
                    hLineColor: () => '#cbd5e1',
                    vLineColor: () => '#cbd5e1',
                },
                margin: [0, 0, 0, 4],
            });

        } else {
            // =========================================================================
            // MINIMALIST STYLE (Aligned with Typography Requirements)
            // =========================================================================

            // Student & Exam Metadata Card (Report Title = 14pt, Headers = 11pt)
            pdfContent.push(
                {
                    text: 'OFFICIAL TERMINAL EXAMINATION REPORT CARD',
                    font: titleFont,
                    style: 'mainTitle',
                    fontSize: 14,
                    bold: true,
                    alignment: 'center',
                    characterSpacing: titleFont === 'Times' ? 0.75 : 0.5,
                    margin: [0, 0, 0, 20],
                },
                {
                    columns: [
                        [
                            { text: `STUDENT NAME: ${student.student_name.toUpperCase()}`, font: studentNameFont, fontSize: 11, bold: true, margin: [0, 0, 0, 3] },
                            { text: `ADMISSION NUMBER: ${student.admission_number.toUpperCase()}`, fontSize: 11, bold: true, margin: [0, 0, 0, 3] },
                            { text: `CLASS & SECTION: ${data.class_name} - ${data.section_name}`, fontSize: 11, bold: true, margin: [0, 0, 0, 3] },
                        ],
                        [
                            { text: `EXAMINATION: ${data.exam.name || 'Terminal Exam'}`, fontSize: 11, bold: true, alignment: 'right', margin: [0, 0, 0, 3] },
                            { text: `ACADEMIC TERM: ${data.term_name}`, fontSize: 11, bold: true, alignment: 'right', margin: [0, 0, 0, 3] },
                            { text: `SESSION: ${data.session_name}`, fontSize: 11, bold: true, alignment: 'right', margin: [0, 0, 0, 3] },
                        ],
                    ],
                    margin: [0, 0, 0, 10],
                }
            );

            // Dynamic Subject Table Headers based on CA Count (Subject Table = 10pt)
            const headerRow: any[] = [
                { text: '#', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'SUBJECT', style: 'tableHeader', fontSize: 9 },
            ];

            headerRow.push({ text: ca1Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            if (caCount >= 2) {
                headerRow.push({ text: ca2Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            }
            if (caCount >= 3) {
                headerRow.push({ text: ca3Label.toUpperCase(), style: 'tableHeader', alignment: 'center', fontSize: 9 });
            }

            headerRow.push(
                { text: 'EXAM', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'TOTAL', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'GRADE', style: 'tableHeader', alignment: 'center', fontSize: 9 },
                { text: 'REMARK', style: 'tableHeader', alignment: 'center', fontSize: 9 }
            );

            const tableBody: any[] = [headerRow];

            student.marks.forEach((subject, subIndex) => {
                const isAbsent = isMarkAbsent(subject);
                const row: any[] = [
                    { text: (subIndex + 1).toString(), alignment: 'center', fontSize: 9 },
                    { text: subject.subject_name, fontSize: 9, bold: true },
                ];

                row.push({ text: isAbsent ? '—' : (subject.ca1 !== null && subject.ca1 !== undefined ? subject.ca1.toString() : '—'), alignment: 'center', fontSize: 9 });
                if (caCount >= 2) {
                    row.push({ text: isAbsent ? '—' : (subject.ca2 !== null && subject.ca2 !== undefined ? subject.ca2.toString() : '—'), alignment: 'center', fontSize: 9 });
                }
                if (caCount >= 3) {
                    row.push({ text: isAbsent ? '—' : (subject.ca3 !== null && subject.ca3 !== undefined ? subject.ca3.toString() : '—'), alignment: 'center', fontSize: 9 });
                }

                row.push(
                    { text: isAbsent ? '—' : (subject.exam_score !== null && subject.exam_score !== undefined ? subject.exam_score.toString() : '—'), alignment: 'center', fontSize: 9 },
                    { text: isAbsent ? 'ABS' : subject.total_score.toString(), alignment: 'center', fontSize: 9, bold: true },
                    { text: isAbsent ? 'ABS' : (subject.grade || '—'), alignment: 'center', fontSize: 9, bold: true },
                    { text: isAbsent ? 'Absent' : (subject.teacher_comment || subject.remark || '—'), font: remarksFont, fontSize: 9, italics: true }
                );

                tableBody.push(row);
            });

            const widths: (number | string)[] = [20, '*'];
            widths.push(40); // CA1
            if (caCount >= 2) widths.push(40); // CA2
            if (caCount >= 3) widths.push(40); // CA3
            widths.push(45); // Exam
            widths.push(45); // Total
            widths.push(40); // Grade
            widths.push(65); // Remark

            pdfContent.push({
                table: {
                    headerRows: 1,
                    widths,
                    body: tableBody,
                },
                layout: {
                    fillColor: (rowIndex: number) => {
                        if (rowIndex === 0) return '#f8fafc';
                        return rowIndex % 2 === 0 ? '#fafafa' : null;
                    },
                    hLineColor: () => '#cbd5e1',
                    vLineColor: () => '#e2e8f0',
                },
                margin: [0, 0, 0, 10],
            });

            // Minimalist Summary (Summary Metrics = 9pt)
            pdfContent.push({
                columns: [
                    [
                        { text: `TOTAL SCORE: ${student.total_score}`, fontSize: 9, bold: true, margin: [0, 0, 0, 2] },
                        { text: `AVERAGE SCORE: ${overallAverage}%`, fontSize: 9, bold: true, margin: [0, 0, 0, 2] },
                    ],
                    [
                        { text: `POSITION IN CLASS: ${student.class_position} of ${totalStudentsInClass}`, fontSize: 9, bold: true, alignment: 'right', margin: [0, 0, 0, 2] },
                        { text: `SUBJECTS EVALUATED: ${student.subjects_count}`, fontSize: 9, bold: true, alignment: 'right', margin: [0, 0, 0, 2] },
                    ],
                ],
                margin: [0, 0, 0, 8],
            });

            if (resolvedNextTerm) {
                const nextTermCols: any[] = [
                    {
                        text: [
                            { text: 'NEXT TERM BEGINS: ', bold: true, color: '#334155' },
                            {
                                text: `${nextTermDateLabel || 'TBA'} (${resolvedNextTerm.name})`,
                                bold: true,
                                color: '#0f172a',
                            },
                        ],
                        fontSize: 9,
                        alignment: 'left',
                    },
                    {
                        text: [
                            { text: 'NEXT TERM SCHOOL FEE: ', bold: true, color: '#334155' },
                            {
                                text: nextTermFeeLabel || '______________________',
                                bold: Boolean(nextTermFeeLabel),
                                color: nextTermFeeLabel ? '#0f172a' : '#64748b',
                            },
                        ],
                        fontSize: 9,
                        alignment: 'left',
                    },
                ];

                pdfContent.push({
                    columns: nextTermCols,
                    columnGap: 16,
                    margin: [0, 0, 0, 8],
                });
            }

            // Minimalist Remarks & Attached Signatures (Remarks = 9pt, Principal Name & Title = 9pt)
            const minPrincipalStack: any[] = [
                { text: "PRINCIPAL'S SIGNATURE & STAMP", fontSize: 9, bold: true, alignment: 'right', margin: [0, 0, 0, 4] },
            ];

            if (data.school.stamp_base64) {
                minPrincipalStack.push({
                    image: data.school.stamp_base64,
                    fit: [130, 48],
                    alignment: 'right',
                    margin: [0, 0, 0, 2],
                });
            } else {
                minPrincipalStack.push({
                    text: '',
                    margin: [0, 0, 0, 18],
                });
            }

            minPrincipalStack.push(
                { text: '__________________________________', fontSize: 8, alignment: 'right' },
                { text: (data.school.principal_name || 'The Principal').toUpperCase(), font: titleFont, fontSize: 9, bold: true, alignment: 'right', margin: [0, 3, 0, 1] },
                { text: 'Principal / Head of School', fontSize: 9, color: '#475569', alignment: 'right' }
            );

            pdfContent.push(
                {
                    table: {
                        widths: ['*'],
                        body: [
                            [
                                {
                                    text: [
                                        { text: "FORM MASTER'S REMARK: ", bold: true, fontSize: 9 },
                                        { text: student.remarks.teacher || 'Satisfactory academic performance.', font: remarksFont, fontSize: 9, italics: true },
                                    ],
                                },
                            ],
                            [
                                {
                                    text: [
                                        { text: "PRINCIPAL'S REMARK: ", bold: true, fontSize: 9 },
                                        { text: student.remarks.principal || 'Promising results shown. Keep striving for excellence.', font: remarksFont, fontSize: 9, italics: true },
                                    ],
                                },
                            ],
                        ],
                    },
                    layout: {
                        hLineColor: () => '#e2e8f0',
                        vLineColor: () => '#e2e8f0',
                    },
                    margin: [0, 0, 0, 12],
                },
                {
                    columns: [
                        {
                            stack: [
                                { text: 'FORM MASTER SIGNATURE', fontSize: 9, bold: true, margin: [0, 0, 0, 32] },
                                { text: '__________________________________', fontSize: 8 },
                            ],
                        },
                        {
                            stack: minPrincipalStack,
                        },
                    ],
                    margin: [0, 0, 0, 0],
                }
            );
        }

        // Page break after each student except the last one
        if (!isLastStudent) {
            pdfContent.push({ text: '', pageBreak: 'after' });
        }

        const currentCount = index + 1;
        const compilingPct = Math.max(1, Math.round((currentCount / totalStudents) * 45));
        options.onProgress?.({
            stage: 'compiling',
            current: currentCount,
            total: totalStudents,
            percentage: compilingPct,
            message: `Compiling student ${currentCount} of ${totalStudents}: ${student.student_name}`,
        });

        // Yield control to let browser re-render UI and animate progress
        if (index % 2 === 0 || isLastStudent) {
            await new Promise((resolve) => setTimeout(resolve, 0));
        }
    }

    // Document Definition
    const docDefinition: any = {
        pageSize: 'A4',
        pageMargins: [leftMargin, topMargin, rightMargin, bottomMargin],
        content: pdfContent,
        styles: {
            mainTitle: {
                font: titleFont,
                fontSize: 14,
                bold: true,
                color: '#0f172a',
            },
            tableHeader: {
                fontSize: 9,
                bold: true,
                color: '#1e293b',
            },
            summaryLabel: {
                fontSize: 8,
                bold: true,
                color: '#64748b',
                alignment: 'center',
            },
            summaryValue: {
                fontSize: 9,
                bold: true,
                color: '#0f172a',
                alignment: 'center',
            },
        },
        defaultStyle: {
            font: bodyFont,
            fontSize: 9,
            color: '#0f172a',
            lineHeight: 1.15,
        },
    };

    // Embed Letterhead background image if requested
    if (options.useLetterheadImage && data.school.letterhead_base64) {
        docDefinition.background = () => [
            {
                image: data.school.letterhead_base64,
                width: 595.28,
                height: 841.89,
                margin: [0, 0],
            },
        ];
    }

    const safeClassName = data.class_name.replace(/[^a-zA-Z0-9_-]/g, '_');
    const safeSectionName = data.section_name.replace(/[^a-zA-Z0-9_-]/g, '_');
    const safeTermName = data.term_name.replace(/[^a-zA-Z0-9_-]/g, '_');
    const filename = `Report_Cards_${safeClassName}_${safeSectionName}_${safeTermName}.pdf`;

    options.onProgress?.({
        stage: 'rendering',
        current: totalStudents,
        total: totalStudents,
        percentage: 50,
        message: 'Assembling document structure...',
    });
    await new Promise((resolve) => setTimeout(resolve, 20));

    let currentPct = 50;
    const onPdfProgress = (progressRatio: number) => {
        const mapped = 50 + Math.round(progressRatio * 45); // 50% to 95%
        if (mapped > currentPct) {
            currentPct = Math.min(95, mapped);
            options.onProgress?.({
                stage: 'rendering',
                current: totalStudents,
                total: totalStudents,
                percentage: currentPct,
                message: `Rendering PDF pages (${currentPct}%)...`,
            });
        }
    };

    if (typeof (pdfMake as any).setProgressCallback === 'function') {
        try {
            (pdfMake as any).setProgressCallback(onPdfProgress);
        } catch {
            // ignore
        }
    }

    const progressTicker = setInterval(() => {
        if (currentPct < 92) {
            currentPct += 2;
            options.onProgress?.({
                stage: 'rendering',
                current: totalStudents,
                total: totalStudents,
                percentage: currentPct,
                message: `Rendering PDF pages (${currentPct}%)...`,
            });
        }
    }, 250);

    try {
        const pdfDoc = (pdfMake as any).createPdf(docDefinition, {
            progressCallback: onPdfProgress,
        });

        await pdfDoc.download(filename);
    } finally {
        clearInterval(progressTicker);
        if (typeof (pdfMake as any).setProgressCallback === 'function') {
            try {
                (pdfMake as any).setProgressCallback(null);
            } catch {
                // ignore
            }
        }
    }

    options.onProgress?.({
        stage: 'complete',
        current: totalStudents,
        total: totalStudents,
        percentage: 100,
        message: 'Consolidated PDF generated! Triggering download...',
    });
}
