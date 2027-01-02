import React, { useState } from "react";
import { usePage } from "@inertiajs/react";
import { Card } from "@/Components/Card";
import { Button } from "@/Components/Buttons";
import { ArrowDownTrayIcon } from "@heroicons/react/24/outline";

/**
 * 会計システム向けの売上CSVを、発行日の期間を指定して書き出す。
 * ファイルのダウンロードはInertiaではなく通常のページ移動で行う。
 */
export default function AccountingExport() {
    const { auth } = usePage().props;
    const [startDate, setStartDate] = useState("");
    const [endDate, setEndDate] = useState("");

    if (!auth?.adminPermissions?.includes("invoice.export-accounting")) {
        return null;
    }

    const isValid = startDate && endDate && startDate <= endDate;

    const handleDownload = () => {
        window.location.assign(
            route("admin.invoice.export-accounting", {
                start_date: startDate,
                end_date: endDate,
            }),
        );
    };

    const inputClass =
        "mt-1 block rounded-md border-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 text-sm";

    return (
        <Card>
            <div className="p-4 flex flex-col sm:flex-row sm:items-end gap-3">
                <div className="text-sm font-semibold text-slate-700 dark:text-slate-200 sm:mr-2 sm:self-center">
                    会計用CSV（発行日の期間）
                </div>
                <label className="text-sm text-slate-500 dark:text-slate-400">
                    開始日
                    <input
                        type="date"
                        value={startDate}
                        onChange={(e) => setStartDate(e.target.value)}
                        className={inputClass}
                    />
                </label>
                <label className="text-sm text-slate-500 dark:text-slate-400">
                    終了日
                    <input
                        type="date"
                        value={endDate}
                        onChange={(e) => setEndDate(e.target.value)}
                        className={inputClass}
                    />
                </label>
                <Button
                    variant="secondary"
                    icon={ArrowDownTrayIcon}
                    onClick={handleDownload}
                    disabled={!isValid}
                >
                    会計用CSVを書き出す
                </Button>
            </div>
        </Card>
    );
}
