import ExcelJS from 'exceljs';

export type CheckExportReport={code:string;store:string;date:string;status:'draft'|'completed'|'cancelled';createdAt:string;createdBy:string;completedAt:string|null;completedBy:string;note:string;unsaved?:boolean};
export type CheckExportLine={code:string;name:string;unit:string;factor:number;system:number;actual:number|null;resolution:string;note:string};
const resolutions:Record<string,string>={adjustment:'Đã đối chiếu / chênh lệch thực tế',missing_receipt:'Thiếu phiếu nhập — chờ bổ sung',missing_issue:'Thiếu phiếu xuất — chờ bổ sung'};

export function buildInventoryCheckWorkbook(report:CheckExportReport,lines:readonly CheckExportLine[]){
 const book=new ExcelJS.Workbook();book.creator='TN Services';book.created=new Date();book.calcProperties.fullCalcOnLoad=true;
 const sheet=book.addWorksheet('Phiếu kiểm kho',{views:[{state:'frozen',ySplit:9}],pageSetup:{orientation:'landscape',paperSize:9,fitToPage:true,fitToWidth:1,fitToHeight:0,printTitlesRow:'1:9'}});
 sheet.columns=[8,22,34,18,18,18,18,18,38,48].map(width=>({width}));
 const status=report.status==='completed'?'Đã chốt':report.status==='cancelled'?'Đã hủy':'Nháp';
 const metadata=[
  'PHIẾU KIỂM KHO',
  `Mã phiếu: ${report.code} · Ngày kiểm: ${report.date}`,
  `Kho: ${report.store} · Trạng thái: ${status}${report.unsaved?' · Dữ liệu đang nhập / chưa lưu':''}`,
  `Tạo lúc: ${report.createdAt||'Chưa lưu'} · Người tạo: ${report.createdBy||'—'}`,
  report.completedAt?`Chốt lúc: ${report.completedAt} · Người chốt: ${report.completedBy||'—'}`:'Chưa chốt kiểm kho',
  `Ghi chú: ${report.note||'—'}`,
  'Số lượng theo đơn vị ghi ở từng dòng. Ô trống là chưa kiểm; số 0 là đã kiểm và hết hàng.',
  `Đã kiểm: ${lines.filter(line=>line.actual!==null).length}/${lines.length} mặt hàng`,
 ];
 for(let i=0;i<metadata.length;i++){sheet.mergeCells(i+1,1,i+1,10);const cell=sheet.getCell(i+1,1);cell.value=metadata[i];cell.alignment={wrapText:true,vertical:'middle'};sheet.getRow(i+1).height=i===5?42:28;}
 sheet.getCell('A1').font={bold:true,size:18,color:{argb:'FF065F46'}};
 sheet.getCell('A3').font={bold:true,color:{argb:report.status==='completed'?'FF065F46':'FF92400E'}};
 sheet.getRow(9).values=['STT','Mã mặt hàng','Tên mặt hàng','Đơn vị','Tồn máy','Tồn thực','Chênh lệch','Kết quả','Xử lý','Giải trình / lý do'];
 sheet.getRow(9).height=32;
 sheet.getRow(9).eachCell(cell=>{cell.fill={type:'pattern',pattern:'solid',fgColor:{argb:'FF065F46'}};cell.font={bold:true,color:{argb:'FFFFFFFF'}};cell.alignment={wrapText:true,vertical:'middle'};});
 lines.forEach((line,index)=>{
  if(!Number.isFinite(line.factor)||line.factor<=0||!Number.isFinite(line.system)||(line.actual!==null&&(!Number.isFinite(line.actual)||line.actual<0)))throw new Error(`Số kiểm kho không hợp lệ: ${line.name}`);
  const system=line.system/line.factor,actual=line.actual===null?null:line.actual/line.factor;
  const difference=actual===null?null:Math.round((actual-system)*1e6)/1e6;
  const matched=line.actual!==null&&Math.abs(line.actual-line.system)<0.0005;
  const row=sheet.getRow(index+10);
  row.values=[index+1,line.code,line.name,line.unit,system,actual,null,actual===null?'Chưa kiểm':matched?'Đủ':(difference ?? 0)<0?'Thiếu':'Dư',resolutions[line.resolution]||line.resolution,line.note];
  if(difference!==null)row.getCell(7).value={formula:`ROUND(F${row.number}-E${row.number},6)`,result:difference};
  for(let col=5;col<=7;col++)row.getCell(col).numFmt='#,##0.######;[Red]-#,##0.######';
  row.eachCell({includeEmpty:true},cell=>{cell.alignment={vertical:'top',wrapText:true};if(index%2===1)cell.fill={type:'pattern',pattern:'solid',fgColor:{argb:'FFF0FDF4'}};});
  row.height=Math.max(36,Math.ceil(line.note.length/40)*18,Math.ceil(line.name.length/27)*18);
 });
 sheet.autoFilter={from:{row:9,column:1},to:{row:Math.max(9,lines.length+9),column:10}};
 return book;
}

export async function exportInventoryCheck(report:CheckExportReport,lines:readonly CheckExportLine[]){
 const bytes=await buildInventoryCheckWorkbook(report,lines).xlsx.writeBuffer();
 const url=URL.createObjectURL(new Blob([bytes],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}));
 const anchor=document.createElement('a');anchor.href=url;
 anchor.download=`phieu-kiem-kho-${report.code||report.date}${report.unsaved?'-chua-luu':''}.xlsx`.replace(/[<>:"/\\|?*]/g,'-');
 document.body.appendChild(anchor);
 try{anchor.click();}finally{anchor.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);}
}
